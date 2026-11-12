<?php

namespace App\Services\ThunderBot;

use App\Models\ProductSource;

/**
 * Maps product_sources.type → adapter class.
 *
 * The mapping lives in config/messenger.php under `product_source_adapters`
 * so new backends (shopify, woocommerce, manual, ...) only need a class
 * plus one mapping line — zero changes to the pipeline.
 */
class ProductSourceRegistry
{
    /**
     * Resolve the adapter for a product source at runtime.
     * Returns null when no source is connected or the type is unknown.
     */
    public static function adapterFor(?ProductSource $source): ?ProductSourceAdapter
    {
        $type = $source?->type;
        if (!$type) {
            return null;
        }

        $class = config("messenger.product_source_adapters.{$type}");
        if (!is_string($class) || !class_exists($class)) {
            return null;
        }

        $adapter = new $class($source);

        return $adapter instanceof ProductSourceAdapter ? $adapter : null;
    }

    /** All registered product source types (for dashboard dropdowns). */
    public static function supportedTypes(): array
    {
        return array_keys(config('messenger.product_source_adapters', []));
    }
}
