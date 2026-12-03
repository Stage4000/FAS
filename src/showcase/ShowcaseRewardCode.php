<?php
declare(strict_types=1);

namespace FAS\Showcase;

final class ShowcaseRewardCode
{
    public static function generate(): string
    {
        return 'SHOWCASE-' . strtoupper(bin2hex(random_bytes(16)));
    }

    public static function matches(string $code): bool
    {
        return preg_match('/\ASHOWCASE-[0-9A-F]{32}\z/D', $code) === 1;
    }
}
