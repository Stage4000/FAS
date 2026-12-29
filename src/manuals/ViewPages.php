<?php
declare(strict_types=1);
namespace FAS\Manuals;
require_once __DIR__ . '/ReviewedViewText.php';

/** Read-only access to bounded, exact-source public rasters outside the web root. */
final class ViewPages
{
    public const MAX_EDGE = 1800;
    public const MAX_IMAGE_BYTES = 2000000;
    public const MAX_MANIFEST_BYTES = 1048576;
    public const MAX_PAGES = 5000;

    private function __construct(private string $directory, private array $rows,
        private int $manualId, private string $sourceSha, private ?string $textSha, private string $manifestSha) {}

    public static function open(string $originalRoot, string $webRoot, int $manualId, string $sha): self
    {
        if ($manualId < 1 || !self::digest($sha)) {
            throw new \UnexpectedValueException('Invalid view record');
        }
        // Reuse the existing protected-root validation; never construct from URL paths.
        new ManualStorage($originalRoot, $webRoot);
        $root = realpath($originalRoot);
        if (!is_string($root)) throw new \UnexpectedValueException('View storage not found');
        $dir = $root . DIRECTORY_SEPARATOR . 'view-pages' . DIRECTORY_SEPARATOR .
            $manualId . DIRECTORY_SEPARATOR . $sha;
        if (realpath($dir) !== $dir || !is_dir($dir)) {
            throw new \UnexpectedValueException('View storage not found');
        }
        $raw = self::readRegular($dir, 'view.json', self::MAX_MANIFEST_BYTES);
        $manifest = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
        if (!is_array($manifest) || ($manifest['version'] ?? null) !== 1 ||
            ($manifest['complete'] ?? null) !== true || ($manifest['manual_id'] ?? null) !== $manualId ||
            ($manifest['source_sha256'] ?? null) !== $sha ||
            !isset($manifest['pages']) || !is_array($manifest['pages']) ||
            !array_is_list($manifest['pages']) || count($manifest['pages']) < 1 ||
            count($manifest['pages']) > self::MAX_PAGES ||
            ($manifest['total_pages'] ?? null) !== count($manifest['pages'])) {
            throw new \UnexpectedValueException('Incomplete or mismatched view manifest');
        }
        $rows = [];
        foreach ($manifest['pages'] as $i => $record) {
            if (!is_array($record) || ($record['page'] ?? null) !== $i + 1 ||
                !self::positive($record['width'] ?? null, self::MAX_EDGE) ||
                !self::positive($record['height'] ?? null, self::MAX_EDGE) ||
                !self::positive($record['bytes'] ?? null, self::MAX_IMAGE_BYTES) ||
                !self::digest($record['sha256'] ?? null)) {
                throw new \UnexpectedValueException('Invalid view page record');
            }
            // Intentionally discard any arbitrary path or text held in private metadata.
            $rows[] = [
                'width' => $record['width'], 'height' => $record['height'],
                'bytes' => $record['bytes'], 'sha256' => $record['sha256'],
            ];
        }
        return new self($dir, $rows, $manualId, $sha,
            self::digest($manifest['reviewed_text_sha256'] ?? null) ? $manifest['reviewed_text_sha256'] : null, hash('sha256', $raw));
    }

    public function browserManifest(): array
    {
        $manifest = ['complete' => true, 'pages' => array_map(
            static fn(array $page): array => ['width' => $page['width'], 'height' => $page['height']],
            $this->rows
        )];
        // Optional invalid/stale text never prevents the verified page images opening.
        try {
            $text = $this->reviewedText();
            if ($text->hasText()) $manifest['text_available'] = true;
            if ($text->hasOutline()) $manifest['outline_available'] = true;
        } catch (\Throwable $error) {}
        return $manifest;
    }

    public function reviewedText(): ReviewedViewText
    {
        if ($this->textSha === null) throw new \OutOfBoundsException('Reviewed page text unavailable');
        $raw = self::readRegular($this->directory, 'reviewed-text.json', ReviewedViewText::MAX_BUNDLE_BYTES);
        if (!hash_equals($this->textSha, hash('sha256', $raw))) throw new \UnexpectedValueException('Text does not match approval receipt');
        return $this->validateReviewedText($raw);
    }

    public function validateReviewedText(string $raw): ReviewedViewText
    {
        return ReviewedViewText::fromJson($raw, $this->manualId, $this->sourceSha, $this->rows);
    }

    /** Exact digest is explicitly selected in private configuration for an already-published title. */
    public function machineSearch(mixed $receipt): MachineViewSearch
    {
        if (!self::digest($receipt)) throw new \OutOfBoundsException('Machine search unavailable');
        require_once __DIR__ . '/MachineViewSearch.php';
        $raw = self::readRegular($this->directory, 'machine-search.json', MachineViewSearch::MAX_BYTES);
        if (!hash_equals($receipt, hash('sha256', $raw))) throw new \UnexpectedValueException('Machine search receipt changed');
        return MachineViewSearch::fromJson($raw, $this->manualId, $this->sourceSha, $this->manifestSha, $this->rows);
    }

    public function pageBytes(int $page): string
    {
        if ($page < 1 || $page > count($this->rows)) {
            throw new \OutOfBoundsException('View page not found');
        }
        $record = $this->rows[$page - 1];
        $data = self::readRegular($this->directory, sprintf('page-%04d-1800.webp', $page), $record['bytes']);
        if (strlen($data) !== $record['bytes'] || !hash_equals($record['sha256'], hash('sha256', $data)) ||
            substr($data, 0, 4) !== 'RIFF' || substr($data, 8, 4) !== 'WEBP') {
            throw new \UnexpectedValueException('View page does not match receipt');
        }
        $dimensions = @getimagesizefromstring($data);
        if (!is_array($dimensions) || ($dimensions[2] ?? null) !== IMAGETYPE_WEBP ||
            ($dimensions[0] ?? null) !== $record['width'] ||
            ($dimensions[1] ?? null) !== $record['height']) {
            throw new \UnexpectedValueException('View page geometry does not match receipt');
        }
        return $data;
    }

    private static function positive(mixed $value, int $max): bool
    {
        return is_int($value) && $value > 0 && $value <= $max;
    }

    private static function digest(mixed $value): bool
    {
        return is_string($value) && preg_match('/\A[0-9a-f]{64}\z/D', $value) === 1;
    }

    private static function readRegular(string $dir, string $name, int $max): string
    {
        $path = $dir . DIRECTORY_SEPARATOR . $name;
        if (realpath($path) !== $path || !is_file($path)) {
            throw new \UnexpectedValueException('Missing view artifact');
        }
        $handle = @fopen($path, 'rb');
        if (!is_resource($handle)) throw new \UnexpectedValueException('Unreadable view artifact');
        try {
            $stat = fstat($handle);
            if (!$stat || ($stat['mode'] & 0170000) !== 0100000 ||
                $stat['size'] < 1 || $stat['size'] > $max) {
                throw new \UnexpectedValueException('Invalid view artifact size');
            }
            $value = stream_get_contents($handle, $max + 1);
            if (!is_string($value) || strlen($value) !== $stat['size']) {
                throw new \UnexpectedValueException('Changed view artifact');
            }
            return $value;
        } finally {
            fclose($handle);
        }
    }
}
