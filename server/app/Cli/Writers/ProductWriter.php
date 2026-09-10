<?php

namespace App\Cli\Writers;

use App\Product;
use App\Utils\ProductUtil;
use App\Variation;

/**
 * Creates and updates products.
 *
 * A product is not one row. It is a product, a product_variation and a
 * variation, and a price lives on the last of those. Inserting only the first
 * gives something that appears in the product list, cannot be sold, and has no
 * price — so the variation is created through ProductUtil, the same call the
 * product form makes.
 *
 * Only single products are created here. A variable product needs its
 * attribute values chosen from the business's own variation templates, which
 * is a conversation a command line is a poor place to have; those are still
 * made on the screen.
 */
class ProductWriter
{
    public static function describe()
    {
        return [
            'create' => [
                'required' => ['name', 'unit_id'],
                'optional' => ['sku', 'category_id', 'sub_category_id', 'brand_id', 'tax',
                    'tax_type', 'enable_stock', 'alert_quantity', 'purchase_price',
                    'selling_price', 'product_description', 'not_for_selling', 'barcode_type'],
                'notes' => 'Creates a single product. unit_id, category_id, brand_id and tax '
                    .'come from the units, categories, brands and tax_rates resources. '
                    .'tax_type is inclusive or exclusive (default exclusive). '
                    .'enable_stock 1 for something you hold stock of, 0 for a service. '
                    .'Leave sku out and one is generated. '
                    .'Prices are exclusive of tax unless tax_type is inclusive.',
            ],
            'update' => [
                'required' => ['id'],
                'optional' => ['name', 'category_id', 'sub_category_id', 'brand_id', 'tax',
                    'tax_type', 'alert_quantity', 'product_description', 'not_for_selling',
                    'is_inactive', 'purchase_price', 'selling_price'],
                'notes' => 'Prices update the product\'s single variation. A variable '
                    .'product\'s prices are not editable here.',
            ],
        ];
    }

    public static function create(array $input, $business_id, $user_id)
    {
        $util = app(ProductUtil::class);

        foreach (['name', 'unit_id'] as $required) {
            if (empty($input[$required])) {
                throw new \InvalidArgumentException($required.' is required');
            }
        }

        self::assertBelongs($business_id, $input);

        $purchase = (float) ($input['purchase_price'] ?? 0);
        $selling = (float) ($input['selling_price'] ?? 0);

        $preview = [
            'name' => $input['name'],
            'type' => 'single',
            'enable_stock' => (int) ($input['enable_stock'] ?? 0),
            'purchase_price' => $purchase,
            'selling_price' => $selling,
            'sku' => $input['sku'] ?? '(generated)',
        ];

        if (empty($input['commit'])) {
            return array_merge($preview, ['committed' => false]);
        }

        $product = Product::create([
            'name' => trim($input['name']),
            'business_id' => $business_id,
            'created_by' => $user_id,
            'type' => 'single',
            'unit_id' => $input['unit_id'],
            'category_id' => $input['category_id'] ?? null,
            'sub_category_id' => $input['sub_category_id'] ?? null,
            'brand_id' => $input['brand_id'] ?? null,
            'tax' => $input['tax'] ?? null,
            'tax_type' => $input['tax_type'] ?? 'exclusive',
            'barcode_type' => $input['barcode_type'] ?? 'C128',
            'enable_stock' => (int) ($input['enable_stock'] ?? 0),
            'alert_quantity' => $input['alert_quantity'] ?? null,
            'product_description' => $input['product_description'] ?? null,
            'not_for_selling' => (int) ($input['not_for_selling'] ?? 0),
            'sku' => trim((string) ($input['sku'] ?? '')) ?: ' ',
        ]);

        // The generated sku is derived from the id, so it can only be set once
        // the row exists — which is why the form does it in this order too.
        if (trim((string) ($input['sku'] ?? '')) === '') {
            $product->sku = $util->generateProductSku($product->id);
            $product->save();
        }

        $util->createSingleProductVariation(
            $product->id, $product->sku, $purchase, $purchase, 0, $selling, $selling
        );

        $variation = Variation::where('product_id', $product->id)->first();

        return [
            'committed' => true,
            'product_id' => $product->id,
            'variation_id' => $variation->id ?? null,
            'sku' => $product->sku,
            'name' => $product->name,
        ];
    }

    public static function update(array $input, $business_id, $user_id)
    {
        $product = Product::where('business_id', $business_id)->find($input['id'] ?? null);

        if (! $product) {
            throw new \InvalidArgumentException('No such product in this business');
        }

        self::assertBelongs($business_id, $input);

        $fields = array_intersect_key($input, array_flip([
            'name', 'category_id', 'sub_category_id', 'brand_id', 'tax', 'tax_type',
            'alert_quantity', 'product_description', 'not_for_selling', 'is_inactive',
        ]));

        $prices = array_intersect_key($input, array_flip(['purchase_price', 'selling_price']));

        if (empty($input['commit'])) {
            return ['committed' => false, 'product_id' => $product->id,
                'would_change' => array_merge($fields, $prices)];
        }

        if ($fields) {
            $product->fill($fields)->save();
        }

        if ($prices) {
            if ($product->type !== 'single') {
                throw new \InvalidArgumentException(
                    'This is a '.$product->type.' product; its prices are set per variation on the screen'
                );
            }

            $variation = Variation::where('product_id', $product->id)->first();

            if ($variation) {
                if (isset($prices['purchase_price'])) {
                    $variation->default_purchase_price = (float) $prices['purchase_price'];
                    $variation->dpp_inc_tax = (float) $prices['purchase_price'];
                }

                if (isset($prices['selling_price'])) {
                    $variation->default_sell_price = (float) $prices['selling_price'];
                    $variation->sell_price_inc_tax = (float) $prices['selling_price'];
                }

                $variation->save();
            }
        }

        return ['committed' => true, 'product_id' => $product->id, 'changed' => array_keys(array_merge($fields, $prices))];
    }

    /**
     * Ids pointing at another business are refused rather than ignored.
     *
     * Silently dropping one would create a product with no category where the
     * caller believes it has one, and the mistake surfaces months later in a
     * report nobody can explain.
     */
    private static function assertBelongs($business_id, array $input)
    {
        $checks = [
            'unit_id' => 'units',
            'category_id' => 'categories',
            'sub_category_id' => 'categories',
            'brand_id' => 'brands',
            'tax' => 'tax_rates',
        ];

        foreach ($checks as $field => $table) {
            if (empty($input[$field])) {
                continue;
            }

            $exists = \DB::table($table)
                ->where('id', $input[$field])
                ->where('business_id', $business_id)
                ->exists();

            if (! $exists) {
                throw new \InvalidArgumentException(
                    $field.' '.$input[$field].' does not exist in this business. '
                    ."Run: erp list {$table}"
                );
            }
        }
    }
}
