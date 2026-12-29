<?php
declare(strict_types=1);
namespace FAS\Manuals;
require_once __DIR__.'/ReviewedViewText.php';

/** Unreviewed machine OCR is a navigation aid, never a reviewed transcription. */
final class MachineViewSearch
{
    public const MAX_BYTES = 8 * 1024 * 1024;
    private function __construct(private array $pages) {}

    public static function fromJson(string $raw, int $id, string $source, string $manifest, array $images): self
    {
        if (strlen($raw) > self::MAX_BYTES || !$images) throw new \UnexpectedValueException('Invalid machine search receipt');
        $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['version'] ?? null) !== 1 || ($data['state'] ?? null) !== 'unreviewed-machine-navigation' ||
            ($data['manual_id'] ?? null) !== $id || ($data['source_sha256'] ?? null) !== $source ||
            ($data['view_manifest_sha256'] ?? null) !== $manifest ||
            ($data['image_set_sha256'] ?? null) !== ReviewedViewText::pageSetHash($images) ||
            !is_array($data['pages'] ?? null) || !array_is_list($data['pages']) || count($data['pages']) !== count($images)) {
            throw new \UnexpectedValueException('Machine search source changed');
        }
        $pages = [];
        foreach ($data['pages'] as $i => $row) {
            if (!is_array($row) || ($row['page'] ?? null) !== $i + 1 ||
                ($row['image_sha256'] ?? null) !== $images[$i]['sha256'] ||
                !array_key_exists('candidate_text', $row)) throw new \UnexpectedValueException('Invalid machine search page');
            $value = $row['candidate_text'];
            if ($value !== null && !self::safeText($value, ReviewedViewText::MAX_PAGE_BYTES)) throw new \UnexpectedValueException('Invalid machine text');
            $pages[] = $value;
        }
        return new self($pages);
    }

    private static function safeText(mixed $v, int $limit): bool
    {
        return is_string($v) && strlen($v) <= $limit && preg_match('//u', $v) === 1 &&
            preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v) !== 1;
    }
    private static function normalized(string $v): string
    {
        return mb_convert_case(trim(preg_replace('/[\p{Z}\s]+/u', ' ', $v)), MB_CASE_FOLD, 'UTF-8');
    }
    public function hasText(): bool
    {
        return count(array_filter($this->pages, static fn($v) => is_string($v) && trim($v) !== '')) > 0;
    }
    public function search(mixed $query): array
    {
        if (!self::safeText($query, 400) || mb_strlen($query, 'UTF-8') > 100) throw new \InvalidArgumentException('Enter up to 100 characters');
        $needle = self::normalized($query);
        if (mb_strlen($needle, 'UTF-8') < 2) throw new \InvalidArgumentException('Enter at least two characters');
        $matches = []; $truncated = false;
        foreach ($this->pages as $i => $v) {
            if ($v === null || $v === '' || mb_strpos(self::normalized($v), $needle, 0, 'UTF-8') === false) continue;
            if (count($matches) === 50) { $truncated = true; break; }
            // Page numbers only: do not expose or describe unverified repair instructions as text.
            $matches[] = $i + 1;
        }
        return ['pages'=>$matches,'truncated'=>$truncated];
    }
}
