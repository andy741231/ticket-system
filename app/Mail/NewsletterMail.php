<?php

namespace App\Mail;

use App\Models\Newsletter\Campaign;
use App\Models\Newsletter\Subscriber;
use App\Services\NewsletterHtmlFormatter;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class NewsletterMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * $isTest: a "Send test" email. Its subject is marked [Test]; tracking is off
     * and the recipient may be an unsaved Subscriber (see CampaignController::sendDraft).
     */
    public function __construct(
        public Campaign $campaign,
        public Subscriber $subscriber,
        public bool $isTest = false
    ) {}

    public $mailer = 'campus_smtp';

    public function envelope(): Envelope
    {
        // Prefer campaign-provided values, then template overrides, then env/config defaults
        $fromAddress = $this->campaign->from_email
            ?: optional($this->campaign->template)->from_email
            ?: env('MAIL_NEWSLETTER_FROM_ADDRESS', config('mail.from.address'));
        $fromName = $this->campaign->from_name
            ?: optional($this->campaign->template)->from_name
            ?: env('MAIL_NEWSLETTER_FROM_NAME', config('mail.from.name', 'UHPH News'));

        $replyTo = trim((string) $this->campaign->reply_to);

        return new Envelope(
            from: new Address($fromAddress, $fromName),
            replyTo: $replyTo !== '' && strcasecmp($replyTo, $fromAddress) !== 0 ? [new Address($replyTo)] : [],
            subject: ($this->isTest ? '[Test] ' : '') . $this->campaign->subject,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.newsletter',
            with: [
                'htmlContent' => (new NewsletterHtmlFormatter())->format(
                    NewsletterHtmlFormatter::insertPreheader(
                        $this->addTrackingAndPersonalization(
                            NewsletterHtmlFormatter::fillDateTokens(
                                NewsletterHtmlFormatter::stripEditorPlaceholders($this->campaign->html_content),
                                now()
                            )
                        ),
                        $this->campaign->preview_text
                    )
                ),
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }

    private function addTrackingAndPersonalization(string $htmlContent): string
    {
        // Build personalization values with sensible fallbacks
        $firstName = $this->subscriber->first_name ?: ($this->subscriber->name ?: '');
        $lastName = $this->subscriber->last_name ?: '';
        $fullName = $this->subscriber->full_name;
        // Get organization from the dedicated column
        $organization = $this->subscriber->organization ?: '';

        // Map token names to values (support both legacy subscriber_* and shorthand tokens)
        $tokenMap = [
            'subscriber_email' => $this->subscriber->email,
            'subscriber_name' => $fullName,
            'subscriber_first_name' => $firstName,
            'subscriber_last_name' => $lastName,
            'unsubscribe_url' => route('newsletter.public.unsubscribe', $this->subscriber->unsubscribe_token),
            'preferences_url' => route('newsletter.public.preferences', $this->subscriber->unsubscribe_token),
            'campaign_name' => $this->campaign->name,
            'view_in_browser_url' => route('newsletter.public.campaign.view', $this->campaign->id),

            // Shorthand/common aliases
            'email' => $this->subscriber->email,
            'name' => $fullName,
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => $fullName,
            // New preferred token name
            'organization' => $organization,
            // Backward-compat alias
            'company' => $organization,
            // Browser URL alias
            'browser_url' => route('newsletter.public.campaign.view', $this->campaign->id),
        ];

        // Replace {{ token }} and its entity-escaped form (&#123;&#123; token &#125;&#125;,
        // in case editors encoded braces). Values are HTML-escaped because some come
        // from the public subscribe form, and a callback is used so `$1` or `\` in a
        // value is never treated as a regex backreference.
        foreach ($tokenMap as $token => $value) {
            $escaped = htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
            $quoted = preg_quote($token, '/');
            $htmlContent = preg_replace_callback(
                [
                    '/\{\{\s*' . $quoted . '\s*\}\}/i',
                    '/&#123;&#123;\s*' . $quoted . '\s*&#125;&#125;/i',
                ],
                static fn () => $escaped,
                $htmlContent
            );
        }

        // THEN: Escape any remaining Blade directives to prevent evaluation during view rendering
        $htmlContent = str_replace(['{!!', '{{'], ['&#123;&#123;!', '&#123;&#123;'], $htmlContent);

        // Auto-replace common footer patterns with functional links
        $htmlContent = $this->autoReplaceFooterLinks($htmlContent, $tokenMap);

        // Determine tracking preference (default to enabled when null)
        $trackingEnabled = !$this->isTest && ($this->campaign->enable_tracking ?? true);

        if ($trackingEnabled) {
            // Add tracking pixel for open tracking
            $campaignId = (string)$this->campaign->id;
            $subscriberId = (string)$this->subscriber->id;
            $trackingPixel = '<img src="' . route('newsletter.public.track-open', [
                'campaign' => $campaignId,
                'subscriber' => $subscriberId,
                'token' => hash('sha256', $campaignId . $subscriberId . config('app.key'))
            ]) . '" width="1" height="1" style="display:none;" alt="" />';

            // Add tracking pixel before closing body tag (case-insensitive). If no </body>, append at end.
            if (stripos($htmlContent, '</body>') !== false) {
                $htmlContent = str_ireplace('</body>', $trackingPixel . '</body>', $htmlContent);
            } else {
                $htmlContent .= $trackingPixel;
            }

            // Add click tracking to all links
            $htmlContent = preg_replace_callback(
                '/<a\s+([^>]*href=["\']([^"\']+)["\'][^>]*)>/i',
                function ($matches) {
                    $rawHref = $matches[2];
                    // The href is HTML attribute text (e.g. `&amp;` between query
                    // params). Decode it so the destination we encode, sign and
                    // later redirect to is the real URL, not the escaped markup.
                    $originalUrl = html_entity_decode($rawHref, ENT_QUOTES | ENT_HTML5, 'UTF-8');

                    // Only real web links are tracked: "#", mailto:, tel:, relative
                    // links and unreplaced {{tokens}} are left alone.
                    if (!preg_match('#^https?://#i', $originalUrl)) {
                        return $matches[0];
                    }

                    // Skip if already a tracking URL or unsubscribe link (avoid re-wrapping)
                    if (
                        str_contains($originalUrl, '/newsletter/track-click/') ||
                        str_contains($originalUrl, '/newsletter/public/track-click/') ||
                        str_contains($originalUrl, '/newsletter/unsubscribe/') ||
                        str_contains($originalUrl, '/newsletter/public/unsubscribe/')
                    ) {
                        return $matches[0];
                    }

                    // Query-string format (?u= & ?t=): keeps the base64 payload out
                    // of the path so IIS http.sys's 260-char segment cap cannot 400 it.
                    // Non-URI params are appended by Laravel as an RFC3986 query string.
                    $trackingUrl = route('newsletter.public.track-click', [
                        'campaign' => $this->campaign->id,
                        'subscriber' => $this->subscriber->id,
                        'u' => base64_encode($originalUrl),
                        't' => hash('sha256', $this->campaign->id . $this->subscriber->id . $originalUrl . config('app.key'))
                    ]);

                    $escapedTrackingUrl = htmlspecialchars($trackingUrl, ENT_QUOTES, 'UTF-8');

                    // Rewrite only the href value. A plain str_replace of the URL also
                    // hit other attributes: href="#" turned `background: #c8102e` in the
                    // button's style into a tracking URL.
                    $attrs = preg_replace_callback(
                        '/(\bhref\s*=\s*)(["\'])' . preg_quote($rawHref, '/') . '\2/i',
                        static fn ($m) => $m[1] . $m[2] . $escapedTrackingUrl . $m[2],
                        $matches[1],
                        1
                    );

                    return '<a ' . $attrs . '>';
                },
                $htmlContent
            );
        }


        return $htmlContent;
    }

    private function autoReplaceFooterLinks(string $htmlContent, array $tokenMap): string
    {
        // Ensure URLs are properly encoded
        $unsubscribeUrl = htmlspecialchars($tokenMap['unsubscribe_url'], ENT_QUOTES, 'UTF-8');
        $preferencesUrl = htmlspecialchars($tokenMap['preferences_url'], ENT_QUOTES, 'UTF-8');
        $viewInBrowserUrl = htmlspecialchars($tokenMap['view_in_browser_url'], ENT_QUOTES, 'UTF-8');
        
        // Pattern 1: "Unsubscribe | Update preferences | View in browser"
        $pattern1 = '/Unsubscribe\s*\|\s*Update preferences\s*\|\s*View in browser/i';
        $replacement1 = '<a href="' . $unsubscribeUrl . '" style="color: #007bff; text-decoration: underline;">Unsubscribe</a> | ' .
                       '<a href="' . $preferencesUrl . '" style="color: #007bff; text-decoration: underline;">Update preferences</a> | ' .
                       '<a href="' . $viewInBrowserUrl . '" style="color: #007bff; text-decoration: underline;">View in browser</a>';
        
        $htmlContent = preg_replace($pattern1, $replacement1, $htmlContent);

        // Pattern 1.5: Fix bracketed syntax like [URL]Unsubscribe to proper anchor
        $htmlContent = preg_replace('/\[(https?:\/\/[^\]]+|\/[\w\-\/]+)\]\s*Unsubscribe/i', '<a href="' . $unsubscribeUrl . '" style="color: #007bff; text-decoration: underline;">Unsubscribe</a>', $htmlContent);
        $htmlContent = preg_replace('/\[(https?:\/\/[^\]]+|\/[\w\-\/]+)\]\s*Update preferences/i', '<a href="' . $preferencesUrl . '" style="color: #007bff; text-decoration: underline;">Update preferences</a>', $htmlContent);
        $htmlContent = preg_replace('/\[(https?:\/\/[^\]]+|\/[\w\-\/]+)\]\s*View in browser/i', '<a href="' . $viewInBrowserUrl . '" style="color: #007bff; text-decoration: underline;">View in browser</a>', $htmlContent);

        // Pattern 2: Individual text replacements
        $patterns = [
            '/\bUnsubscribe\b(?![^<]*<\/a>)/i' => '<a href="' . $unsubscribeUrl . '" style="color: #007bff; text-decoration: underline;">Unsubscribe</a>',
            '/\bUpdate preferences\b(?![^<]*<\/a>)/i' => '<a href="' . $preferencesUrl . '" style="color: #007bff; text-decoration: underline;">Update preferences</a>',
            '/\bView in browser\b(?![^<]*<\/a>)/i' => '<a href="' . $viewInBrowserUrl . '" style="color: #007bff; text-decoration: underline;">View in browser</a>',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $htmlContent = preg_replace($pattern, $replacement, $htmlContent);
        }

        return $htmlContent;
    }
}
