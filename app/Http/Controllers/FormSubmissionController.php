<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFormSubmissionRequest;
use App\Jobs\SendFormSubmissionAcknowledgement;
use App\Mail\FormSubmissionReceived;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Website;
use App\Services\FormDataSanitiser;
use App\Services\FormResolver;
use App\Services\FormSettingsResolver;
use App\Services\RedirectResolver;
use App\Services\SourceWebsiteResolver;
use App\Services\SpamDetector;
use App\Services\TurnstileVerifier;
use App\Services\WebhookSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;

class FormSubmissionController extends Controller
{
    public function __construct(
        protected SourceWebsiteResolver $sourceWebsiteResolver,
        protected FormResolver $formResolver,
        protected FormSettingsResolver $formSettingsResolver,
        protected FormDataSanitiser $formDataSanitiser,
        protected RedirectResolver $redirectResolver,
        protected WebhookSender $webhookSender,
        protected SpamDetector $spamDetector,
        protected TurnstileVerifier $turnstileVerifier,
    ) {}

    public function store(StoreFormSubmissionRequest $request): mixed
    {
        if ($this->isRateLimited($request)) {
            return response()->json(['message' => 'Too many requests.'], 429);
        }

        $this->hitRateLimits($request);

        if ($this->honeypotIsFilled($request)) {
            $website = $this->resolveWebsite($request);
            $form = $this->resolveForm($request, $website);
            $submission = $this->createSubmission($request, $website, $form, true, ['honeypot']);

            if ($request->wantsJson() && ! $request->filled('_form_success_url')) {
                return $this->jsonSuccess($submission, $form);
            }

            return redirect($this->redirectResolver->resolveSuccess($request, $website ?: $this->createFallbackWebsite($request), $form ?: $this->createFallbackForm($request)));
        }

        $website = $this->resolveWebsite($request);
        if (! $website) {
            return response()->json(['message' => 'Unable to determine the submitting website.'], 422);
        }

        if (! $website->is_active) {
            return response()->json(['message' => 'This website is disabled.'], 403);
        }

        $form = $this->resolveForm($request, $website);
        if (! $form) {
            return response()->json(['message' => 'Unable to determine the submitting form.'], 422);
        }

        if (! $form->is_active) {
            return response()->json(['message' => 'This form is disabled.'], 403);
        }

        $verification = $this->turnstileVerifier->verify(
            $website,
            $request->string('cf-turnstile-response')->toString(),
            $request->ip(),
        );

        if (! $verification->passed) {
            logger()->log($verification->unavailable ? 'warning' : 'info', 'Form verification rejected', [
                'website_id' => $website->id,
                'form_id' => $form->id,
                'reason' => $verification->reason,
            ]);

            $message = $verification->unavailable
                ? 'Verification is temporarily unavailable. Your enquiry has not been submitted. Please wait a moment, refresh the page and try again.'
                : 'Verification could not be completed. Your enquiry has not been submitted. Please refresh the page and complete the security check again.';
            $status = $verification->unavailable ? 503 : 422;
            $response = $request->wantsJson()
                ? response()->json(['success' => false, 'message' => $message], $status)
                : response($message, $status)->header('Content-Type', 'text/plain; charset=UTF-8');

            return $verification->unavailable ? $response->header('Retry-After', '30') : $response;
        }

        $isContentSpam = $this->spamDetector->isSpam($this->formDataSanitiser->sanitise($request->all()));
        $submission = $this->createSubmission(
            $request,
            $website,
            $form,
            $isContentSpam,
            $isContentSpam ? ['content'] : [],
            $verification->reason,
        );

        if (! $submission->is_spam) {
            $this->sendNotifications($submission);
        }

        if ($submittedSuccessUrl = $this->redirectResolver->resolveSubmittedSuccess($request, $website)) {
            return redirect()->away($submittedSuccessUrl);
        }

        if ($request->wantsJson()) {
            return $this->jsonSuccess($submission, $form);
        }

        return redirect($this->redirectResolver->resolveSuccess($request, $website, $form));
    }

    protected function jsonSuccess(FormSubmission $submission, ?Form $form): JsonResponse
    {
        return response()->json([
            'success' => true,
            'message' => 'Your form was submitted successfully.',
            'submission_id' => $submission->id,
            'form' => ['name' => $form?->name, 'slug' => $form?->slug],
            'conversion_event_id' => $submission->is_spam ? null : hash_hmac(
                'sha256',
                'form-submission:'.$submission->id,
                config('app.key'),
            ),
        ]);
    }

    protected function resolveWebsite(Request $request): ?Website
    {
        $website = $this->sourceWebsiteResolver->resolve($request);

        if ($website) {
            return $website;
        }

        if (! config('forms.auto_register_websites')) {
            return null;
        }

        $domain = $this->domainFromRequest($request);
        if (! $domain) {
            return null;
        }

        $website = Website::query()->create([
            'name' => $domain,
            'auto_discovered' => true,
            'is_active' => true,
            'email_enabled' => true,
            'email_recipients' => [config('forms.default_recipient')],
            'webhook_enabled' => false,
            'first_seen_at' => now(),
        ]);

        $website->domains()->create(['domain' => $domain, 'is_primary' => true]);

        return $website;
    }

    protected function resolveForm(Request $request, ?Website $website): ?Form
    {
        if (! $website) {
            return null;
        }

        $name = $request->input('_form_name', 'Website form');
        $form = $this->formResolver->resolve($website, $name);

        if ($form) {
            return $form;
        }

        if (! config('forms.auto_register_forms')) {
            return null;
        }

        $normalized = $this->formResolver->normalizeName($name);
        $slug = $this->formResolver->slug($normalized);

        return $website->forms()->create([
            'name' => $normalized,
            'slug' => $slug,
            'auto_discovered' => true,
            'is_active' => true,
            'first_seen_at' => now(),
        ]);
    }

    /** @param list<string> $spamReasons */
    protected function createSubmission(Request $request, ?Website $website, ?Form $form, bool $isSpam, array $spamReasons = [], ?string $verificationReason = null): FormSubmission
    {
        $payload = $request->all();
        $sanitised = $this->formDataSanitiser->sanitise($payload);

        $submission = FormSubmission::query()->create([
            'website_id' => $website?->id,
            'form_id' => $form?->id,
            'source_url' => $request->header('referer') ?: $request->header('origin'),
            'source_domain' => $this->domainFromRequest($request),
            'data' => $sanitised,
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
            'is_spam' => $isSpam,
        ]);
        $submission->recordActivity('created', 'Lead received'.($submission->source_domain ? ' from '.$submission->source_domain : '').'.', metadata: [
            'spam_reasons' => $spamReasons,
            'verification_reason' => $verificationReason,
        ]);

        if ($form) {
            $form->update(['last_submission_at' => now()]);
        }

        return $submission;
    }

    protected function sendNotifications(FormSubmission $submission): void
    {
        $form = $submission->form;
        $website = $submission->website;

        if (! $form || ! $website) {
            return;
        }

        $recipients = $this->formSettingsResolver->resolveEmailRecipients($form);
        $enabled = $this->formSettingsResolver->resolveEmailEnabled($form);
        $webhookEnabled = $this->formSettingsResolver->resolveWebhookEnabled($form);

        if ($enabled && ! empty($recipients)) {
            try {
                Mail::to($recipients)->send(new FormSubmissionReceived($submission));
                $submission->update(['email_sent_at' => now()]);
                $submission->recordActivity('team_email_sent', 'New lead notification sent to the team.');
            } catch (\Throwable $e) {
                $submission->update([
                    'email_failed_at' => now(),
                    'email_error' => $e->getMessage(),
                ]);
                $submission->recordActivity('team_email_failed', 'New lead notification could not be sent.');
                logger()->warning('Form email failed', ['error' => $e->getMessage()]);
            }
        }

        $replyToEmail = $submission->replyToEmail();

        if ($replyToEmail && $this->formSettingsResolver->resolveAutoresponderEnabled($form)) {
            SendFormSubmissionAcknowledgement::dispatch(
                $submission,
                $replyToEmail,
                $this->formSettingsResolver->resolveAutoresponderSubject($form, $submission),
                $this->formSettingsResolver->resolveAutoresponderBody($form, $submission),
                $this->formSettingsResolver->resolveAutoresponderFromAddress($form),
                $website->autoresponder_from_name ?: config('mail.from.name'),
                $this->formSettingsResolver->resolveAutoresponderReplyTo($form),
            )->delay(now()->addMinutes($this->formSettingsResolver->resolveAutoresponderDelayMinutes($form)));
        }

        if ($webhookEnabled) {
            try {
                $this->webhookSender->send($submission);
            } catch (\Throwable $e) {
                $submission->update([
                    'webhook_failed_at' => now(),
                    'webhook_error' => $e->getMessage(),
                ]);
                logger()->warning('Form webhook failed', ['error' => $e->getMessage()]);
            }
        }
    }

    protected function domainFromRequest(Request $request): ?string
    {
        $source = $request->header('origin') ?: $request->header('referer');
        if (! $source) {
            return null;
        }

        $parts = parse_url($source);
        if (! $parts || ! isset($parts['host'])) {
            return null;
        }

        $host = strtolower($parts['host']);
        $host = preg_replace('/^www\./i', '', $host);
        $host = idn_to_utf8($host, IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46) ?: $host;

        return $host;
    }

    protected function isRateLimited(Request $request): bool
    {
        return RateLimiter::tooManyAttempts($this->rateLimitKey($request, 'minute'), config('forms.rate_limit_per_minute'))
            || RateLimiter::tooManyAttempts($this->rateLimitKey($request, 'hour'), config('forms.rate_limit_per_hour'));
    }

    protected function hitRateLimits(Request $request): void
    {
        RateLimiter::hit($this->rateLimitKey($request, 'minute'), 60);
        RateLimiter::hit($this->rateLimitKey($request, 'hour'), 3600);
    }

    protected function rateLimitKey(Request $request, string $window): string
    {
        $domain = $this->domainFromRequest($request);

        return 'forms:'.$window.':'.($domain ?: 'unknown').':'.$request->ip();
    }

    protected function honeypotIsFilled(Request $request): bool
    {
        return collect(config('forms.spam.honeypot_fields', []))
            ->contains(fn (string $field): bool => $request->filled($field));
    }
}
