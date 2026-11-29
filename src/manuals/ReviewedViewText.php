<?php
declare(strict_types=1);
namespace FAS\Manuals;

/** Text explicitly reviewed against the exact published raster set; never PDF extraction. */
final class ReviewedViewText
{
    public const MAX_BUNDLE_BYTES = 8 * 1024 * 1024;
    public const MAX_PAGE_BYTES = 32768;
    private function __construct(private array $pages, private array $outline) {}

    public static function pageSetHash(array $images): string
    {
        $rows = [];
        foreach ($images as $index => $image) {
            $rows[] = implode(':', [$index + 1, $image['width'], $image['height'], $image['bytes'], $image['sha256']]);
        }
        return hash('sha256', implode("\n", $rows) . "\n");
    }

    public static function fromJson(string $raw, int $id, string $sourceSha, array $images): self
    {
        if (strlen($raw) > self::MAX_BUNDLE_BYTES || !$images) throw new \UnexpectedValueException('Invalid text bundle');
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['manual_id'] ?? null) !== $id ||
            ($data['source_sha256'] ?? null) !== $sourceSha ||
            ($data['image_set_sha256'] ?? null) !== self::pageSetHash($images) ||
            ($data['approval'] ?? null) !== 'reviewed-raster-ocr-v1' ||
            !self::text($data['approval_reference'] ?? null, 500) || trim($data['approval_reference']) === '' ||
            !is_array($data['pages'] ?? null) || !array_is_list($data['pages']) || count($data['pages']) !== count($images)) {
            throw new \UnexpectedValueException('Text review is absent or belongs to another source');
        }
        $pages = [];
        foreach ($data['pages'] as $index => $page) {
            if (!is_array($page) || ($page['page'] ?? null) !== $index + 1 ||
                ($page['image_sha256'] ?? null) !== $images[$index]['sha256'] ||
                !is_bool($page['ocr_approved'] ?? null)) throw new \UnexpectedValueException('Invalid reviewed text page');
            if ($page['ocr_approved']) {
                if (!self::text($page['text'] ?? null, self::MAX_PAGE_BYTES)) throw new \UnexpectedValueException('Invalid reviewed text');
                $pages[] = $page['text'];
            } else {
                // Unprocessed/restricted pages carry no text, even when the source parser could extract it.
                if (($page['text'] ?? null) !== null) throw new \UnexpectedValueException('Unapproved page text must be absent');
                $pages[] = null;
            }
        }
        $outline = $data['outline'] ?? [];
        if (!is_array($outline) || !array_is_list($outline) || count($outline) > 500) throw new \UnexpectedValueException('Invalid reviewed outline');
        $safeOutline = [];
        foreach ($outline as $entry) {
            if (!is_array($entry) || ($entry['approved'] ?? null) !== true ||
                !is_int($entry['page'] ?? null) || $entry['page'] < 1 || $entry['page'] > count($images) ||
                !self::text($entry['title'] ?? null, 200) || trim($entry['title']) === '') throw new \UnexpectedValueException('Unapproved outline destination');
            // Only numeric internal destinations and bounded plain labels leave private storage.
            $safeOutline[] = ['page' => $entry['page'], 'title' => $entry['title']];
        }
        return new self($pages, $safeOutline);
    }

    private static function text(mixed $value, int $bytes): bool
    {
        return is_string($value) && strlen($value) <= $bytes && preg_match('//u', $value) === 1 &&
            preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $value) !== 1;
    }

    public function hasText(): bool { return count(array_filter($this->pages, static fn($text) => is_string($text) && $text !== '')) > 0; }
    public function hasOutline(): bool { return $this->outline !== []; }
    public function outline(): array { return $this->outline; }
    public function page(int $number): string
    {
        if ($number < 1 || $number > count($this->pages)) throw new \OutOfBoundsException('Page not found');
        return $this->pages[$number - 1] ?? '';
    }
    private static function normalized(string $text): string
    {
        return mb_convert_case(trim(preg_replace('/[\p{Z}\s]+/u', ' ', $text)), MB_CASE_FOLD, 'UTF-8');
    }
    public function search(string $query): array
    {
        if (!self::text($query, 400) || mb_strlen($query, 'UTF-8') > 100) throw new \InvalidArgumentException('Search is too long');
        $needle = self::normalized($query);
        if ($needle === '') throw new \InvalidArgumentException('Enter a word or part number');
        $matches = []; $truncated = false;
        foreach ($this->pages as $index => $text) {
            if ($text === null || $text === '') continue;
            $folded = self::normalized($text);
            $position = mb_strpos($folded, $needle, 0, 'UTF-8');
            if ($position === false) continue;
            if (count($matches) === 50) { $truncated = true; break; }
            $start = max(0, $position - 45); $length = mb_strlen($needle, 'UTF-8') + 135;
            $excerpt = ($start > 0 ? '…' : '') . mb_substr($folded, $start, $length, 'UTF-8');
            if ($start + $length < mb_strlen($folded, 'UTF-8')) $excerpt .= '…';
            $matches[] = ['page' => $index + 1, 'excerpt' => $excerpt];
        }
        return ['matches' => $matches, 'truncated' => $truncated];
    }
}
