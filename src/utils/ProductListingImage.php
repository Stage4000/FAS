<?php
namespace FAS\Utils;

/** Display-only listing selection; never changes imported image references. */
final class ProductListingImage
{
    /** Original primary path, if a non-blank string was actually supplied. */
    public static function sourcePrimary(array $product): ?string
    {
        $primary = $product['image_url'] ?? null;
        return is_string($primary) && trim($primary) !== '' ? $primary : null;
    }

    /** Original ordered gallery references, excluding malformed non-string entries. */
    public static function sourceGallery(array $product): array
    {
        $json = $product['images'] ?? null;
        $images = is_string($json) ? json_decode($json, true) : null;
        // Numeric-keyed JSON objects are not stored gallery lists.
        if (!is_array($images) || !array_is_list($images) || !str_starts_with(ltrim($json), '[')) {
            return [];
        }
        return array_values(array_filter($images, static function ($image): bool {
            return is_string($image) && trim($image) !== '';
        }));
    }

    /** Canonical distinct source references, primary first, without placeholder fallback. */
    public static function sourceReferences(array $product): array
    {
        $primary = self::sourcePrimary($product);
        $references = $primary === null ? [] : [$primary];
        $references = array_merge($references, self::sourceGallery($product));
        return array_values(array_unique(array_map([self::class, 'normalize'], $references)));
    }

    public static function forProduct(array $product): string
    {
        $primary = self::sourcePrimary($product);
        if ($primary !== null) {
            return self::normalize($primary);
        }
        $gallery = self::sourceGallery($product);
        return $gallery !== [] ? self::normalize($gallery[0]) : '/gallery/default.jpg';
    }

    private static function normalize(string $path): string
    {
        $path = trim($path);
        return preg_match('#^https?://#i', $path) ? $path : '/' . ltrim($path, '/');
    }
}
