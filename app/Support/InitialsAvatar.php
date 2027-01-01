<?php

namespace App\Support;

final class InitialsAvatar
{
    /** An inline SVG avatar, so pages do not depend on an external image service. */
    public static function dataUri(?string $name): string
    {
        $words = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $initials = mb_substr($words[0] ?? '?', 0, 1);

        if (count($words) > 1) {
            $initials .= mb_substr($words[array_key_last($words)], 0, 1);
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64"><rect width="64" height="64" fill="#0d2e50"/>'
            .'<text x="32" y="33" fill="#fff" font-family="sans-serif" font-size="28" text-anchor="middle" dominant-baseline="central">'
            .htmlspecialchars(mb_strtoupper($initials), ENT_XML1 | ENT_QUOTES, 'UTF-8')
            .'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
