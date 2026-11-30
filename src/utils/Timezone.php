<?php
/**
 * Timezone utility helpers.
 *
 * The database stores most operational timestamps as UTC-ish SQL strings.
 * Display code should pass stored values through this helper so the viewer sees
 * times in their browser timezone when available, falling back to site timezone.
 */

namespace FAS\Utils;

class Timezone
{
    private const COOKIE_NAME = 'fas_user_timezone';
    private const DEFAULT_TIMEZONE = 'America/Chicago';

    public static function apply(): void
    {
        date_default_timezone_set(self::siteTimezone());
    }

    public static function siteTimezone(): string
    {
        static $timezone = null;

        if ($timezone !== null) {
            return $timezone;
        }

        $timezone = self::DEFAULT_TIMEZONE;
        $configPath = __DIR__ . '/../config/config.php';
        $resolvedPath = realpath($configPath) ?: $configPath;

        if (file_exists($resolvedPath)) {
            try {
                $config = require $resolvedPath;
                $configured = $config['site']['timezone'] ?? '';
                if (self::isValidTimezone($configured)) {
                    $timezone = $configured;
                }
            } catch (\Throwable $e) {
                $timezone = self::DEFAULT_TIMEZONE;
            }
        }

        return $timezone;
    }

    public static function userTimezone(): string
    {
        $cookieTimezone = $_COOKIE[self::COOKIE_NAME] ?? '';

        return self::isValidTimezone($cookieTimezone)
            ? $cookieTimezone
            : self::siteTimezone();
    }

    public static function cookieName(): string
    {
        return self::COOKIE_NAME;
    }

    public static function isValidTimezone($timezone): bool
    {
        return is_string($timezone)
            && $timezone !== ''
            && in_array($timezone, \DateTimeZone::listIdentifiers(), true);
    }

    public static function toUserDateTime($value, string $format = 'M j, Y g:i A', ?string $fallback = null): string
    {
        $dateTime = self::parse($value);

        if (!$dateTime) {
            return $fallback ?? (string)$value;
        }

        $dateTime = $dateTime->setTimezone(new \DateTimeZone(self::userTimezone()));

        return $dateTime->format($format);
    }

    public static function toUserDate($value, string $format = 'M j, Y', ?string $fallback = null): string
    {
        return self::toUserDateTime($value, $format, $fallback);
    }

    public static function toUserIso($value): ?string
    {
        $dateTime = self::parse($value);

        if (!$dateTime) {
            return null;
        }

        $dateTime = $dateTime->setTimezone(new \DateTimeZone(self::userTimezone()));

        return $dateTime->format(\DateTimeInterface::ATOM);
    }

    public static function toUtcTimestamp($value): ?int
    {
        $dateTime = self::parse($value);

        return $dateTime ? $dateTime->getTimestamp() : null;
    }

    public static function toUserInput($value): string
    {
        $dateTime = self::parse($value);

        if (!$dateTime) {
            return '';
        }

        $dateTime = $dateTime->setTimezone(new \DateTimeZone(self::userTimezone()));

        return $dateTime->format('Y-m-d\TH:i');
    }

    public static function fromUserInput($value, bool $rejectNormalization = false, ?string $inputTimezone = null): ?string
    {
        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }

        try {
            $dateTime = new \DateTimeImmutable($raw, new \DateTimeZone($inputTimezone ?? self::userTimezone()));
            if ($rejectNormalization) {
                $errors = \DateTimeImmutable::getLastErrors();
                if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
                    return null;
                }

                // A datetime-local value can name a wall time skipped at a DST transition.
                if (preg_match('/\A(\d{4}-\d{2}-\d{2})[Tt ](\d{2}:\d{2}(?::\d{2})?)(?:\.\d+)?\z/', $raw, $local)) {
                    $format = strlen($local[2]) === 5 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
                    if ($dateTime->format($format) !== $local[1] . 'T' . $local[2]) {
                        return null;
                    }
                }
            }
            return $dateTime->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        } catch (\Throwable $e) {
            return null;
        }
    }

    /**
     * Normalize an optional admin wall-clock input to existing UTC storage.
     * A present but invalid input must not be treated as no expiry.
     */
    public static function adminOptionalWallTime($value, $timezone): ?string
    {
        if (!is_string($value)) {
            throw new \InvalidArgumentException('Enter a valid expiration date and time.');
        }
        if (trim($value, " \t\r\n") === '') {
            return null;
        }
        if (!self::isValidTimezone($timezone) && !(is_string($timezone)
                && str_contains($timezone, '/')
                && in_array($timezone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true))) {
            throw new \InvalidArgumentException('Reload the coupon form to confirm its time zone.');
        }

        $error = 'Enter a valid expiration date and time outside a skipped or repeated clock hour.';
        if (substr($value, 0, 4) === '0000'
                || !preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?\z/', $value)) {
            throw new \InvalidArgumentException($error);
        }
        $format = strlen($value) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
        $wall = \DateTimeImmutable::createFromFormat('!' . $format, $value, new \DateTimeZone('UTC'));
        if (!$wall || $wall->format($format) !== $value) {
            throw new \InvalidArgumentException($error);
        }
        $zone = new \DateTimeZone($timezone);
        $wallSeconds = $wall->getTimestamp();
        $transitions = $zone->getTransitions($wallSeconds - 172800, $wallSeconds + 172800);
        if ($transitions === false) {
            $transitions = [['offset' => $zone->getOffset($wall)]];
        }
        $matches = [];
        foreach ($transitions as $transition) {
            $epoch = $wallSeconds - $transition['offset'];
            if ((new \DateTimeImmutable('@' . $epoch))->setTimezone($zone)->format($format) === $value) {
                $matches[$epoch] = gmdate('Y-m-d H:i:s', $epoch);
            }
        }
        $utc = count($matches) === 1 ? reset($matches) : null;
        if ($utc === null || strlen($utc) !== 19 || substr($utc, 0, 4) === '0000') {
            throw new \InvalidArgumentException($error);
        }
        return $utc;
    }

    public static function timestampElement($value, string $format = 'datetime', array $attributes = []): string
    {
        $dateTime = self::parse($value);

        if (!$dateTime) {
            return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
        }

        $displayFormat = match ($format) {
            'date' => 'M j, Y',
            'time' => 'g:i A',
            default => 'M j, Y g:i A',
        };
        $attributes = array_merge([
            'class' => 'fas-local-time',
            'datetime' => $dateTime->format(\DateTimeInterface::ATOM),
            'data-format' => $format,
        ], $attributes);

        $attributeHtml = '';
        foreach ($attributes as $name => $attributeValue) {
            if ($attributeValue === null || $attributeValue === '') {
                continue;
            }
            $attributeHtml .= ' ' . htmlspecialchars((string)$name, ENT_QUOTES, 'UTF-8')
                . '="' . htmlspecialchars((string)$attributeValue, ENT_QUOTES, 'UTF-8') . '"';
        }

        return '<time' . $attributeHtml . '>'
            . htmlspecialchars(self::toUserDateTime($value, $displayFormat), ENT_QUOTES, 'UTF-8')
            . '</time>';
    }

    private static function parse($value): ?\DateTimeImmutable
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return \DateTimeImmutable::createFromInterface($value);
        }

        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }

        try {
            if (preg_match('/(?:Z|[+-]\d{2}:?\d{2})$/', $raw)) {
                return new \DateTimeImmutable($raw);
            }

            return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
        } catch (\Throwable $e) {
            $timestamp = strtotime($raw);
            if ($timestamp === false) {
                return null;
            }

            return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'));
        }
    }
}
