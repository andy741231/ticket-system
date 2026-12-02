<?php

namespace App\Services;

use TijsVerkoyen\CssToInlineStyles\CssToInlineStyles;

/**
 * Prepares newsletter HTML for sending: inlines the small set of editor
 * utility classes used on <img> elements (position/sizing presets) so the
 * message does not depend on a stylesheet that is not shipped with it.
 * CSS already present in <style> blocks is inlined by the converter as well;
 * authored inline styles keep precedence over these utility defaults.
 */
class NewsletterHtmlFormatter
{
    private const IMAGE_UTILITY_CSS = <<<'CSS'
img.float-left{float:left}
img.float-right{float:right}
img.float-none{float:none}
img.mr-4{margin-right:1rem}
img.ml-4{margin-left:1rem}
img.mb-2{margin-bottom:0.5rem}
img.mx-auto{margin-left:auto;margin-right:auto}
img.block{display:block}
img.w-full{width:100%}
CSS;

    /** Text of the builder's empty image block (EmailBuilder.vue renders it for editing). */
    public const IMAGE_PLACEHOLDER_TEXT = 'Image Placeholder (Click to upload)';

    /**
     * Adds the campaign's preview text (the line inboxes show after the subject)
     * as a hidden block at the start of the email body. Trailing invisible
     * spacers stop clients from padding the preview with the email's first text.
     */
    public static function insertPreheader(string $html, ?string $previewText): string
    {
        $text = trim((string) $previewText);
        if ($text === '') {
            return $html;
        }
        $block = '<div style="display:none;font-size:1px;line-height:1px;max-height:0;max-width:0;opacity:0;overflow:hidden;mso-hide:all;">'
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8')
            . str_repeat('&#847;&zwnj;&nbsp;', 40)
            . '</div>';

        if (preg_match('/<body\b[^>]*>/i', $html, $m, PREG_OFFSET_CAPTURE)) {
            $at = $m[0][1] + strlen($m[0][0]);
            return substr($html, 0, $at) . $block . substr($html, $at);
        }

        return $block . $html;
    }

    /**
     * Remove image blocks that never got an image. The builder shows a dashed
     * "Image Placeholder (Click to upload)" box for them, which is editor UI and
     * must not reach readers.
     */
    public static function stripEditorPlaceholders(string $html): string
    {
        if (!str_contains($html, self::IMAGE_PLACEHOLDER_TEXT)) {
            return $html;
        }

        $text = preg_quote(self::IMAGE_PLACEHOLDER_TEXT, '/');
        // The image block wrapper together with its placeholder box...
        $html = preg_replace('/<div style="display: flow-root;[^"]*">\s*<div[^>]*>\s*' . $text . '\s*<\/div>\s*<\/div>/i', '', $html);
        // ...and any placeholder box left in other markup (e.g. inside columns)
        return preg_replace('/<div[^>]*>\s*' . $text . '\s*<\/div>/i', '', $html);
    }

    /**
     * Fill {{ current_date }} ("December 1, 2026") and {{ current_year }} so a
     * template's header date and copyright stay current. Also handles the
     * entity-encoded brace form some editors produce.
     */
    public static function fillDateTokens(string $html, \DateTimeInterface $date): string
    {
        $date = \Carbon\Carbon::instance($date)->setTimezone(config('app.timezone') ?: 'UTC');
        $values = [
            'current_date' => $date->format('F j, Y'),
            'current_year' => $date->format('Y'),
        ];
        foreach ($values as $token => $value) {
            $html = preg_replace_callback(
                ['/\{\{\s*' . $token . '\s*\}\}/i', '/&#123;&#123;\s*' . $token . '\s*&#125;&#125;/i'],
                static fn () => $value,
                $html
            );
        }

        return $html;
    }

    public function format(string $html): string
    {
        if (trim($html) === '') {
            return $html;
        }

        return (new CssToInlineStyles())->convert($html, self::IMAGE_UTILITY_CSS);
    }
}
