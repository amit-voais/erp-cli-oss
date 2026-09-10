<?php

namespace App\Cli;

/**
 * What the CLI can see, and what it is allowed to do with it.
 *
 * Everything the CLI exposes is declared here and nowhere else. A resource
 * that is not in this list does not exist as far as the CLI is concerned —
 * which is the point: the alternative, letting a caller name any table, hands
 * whoever holds a token the whole database including other people's
 * businesses, the users table and the OAuth tokens themselves.
 *
 * Reading is generic, because reading is the same shape for every resource.
 * Writing is not: an invoice that skips the app's own path gets no invoice
 * number, no tax, no stock movement and no payment status, and looks right in
 * a list while being wrong in every report. So a resource is only writable
 * when there is a writer that goes through the application's own service
 * layer, and the discovery endpoint says plainly which those are.
 */
class ResourceRegistry
{
    /**
     * table          the table to read
     * business_key   the column holding business_id, or null when scoping is
     *                indirect (see `scope`) — every resource must scope one
     *                way or the other
     * columns        what may be read. A whitelist, so a column added later
     *                for something sensitive is not exposed by accident
     * filters        which columns may be filtered on
     * search         columns a free-text search covers
     * order          default sort
     * writer         class handling create/update, or null for read-only
     * scope          optional closure name for indirect business scoping
     */
    public static function all()
    {
        return [
            'contacts' => [
                'label' => 'Customers and suppliers',
                'table' => 'contacts',
                'business_key' => 'business_id',
                'columns' => ['id', 'type', 'supplier_business_name', 'name', 'email', 'mobile',
                    'contact_id', 'tax_number', 'city', 'state', 'country', 'address_line_1',
                    'zip_code', 'credit_limit', 'pay_term_number', 'pay_term_type',
                    'contact_status', 'created_at'],
                'filters' => ['type', 'contact_status', 'city', 'state', 'tax_number', 'contact_id'],
                'search' => ['name', 'supplier_business_name', 'mobile', 'email', 'tax_number'],
                'order' => 'id',
                'writer' => Writers\ContactWriter::class,
            ],

            'products' => [
                'label' => 'Products and services',
                'table' => 'products',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'type', 'sku', 'barcode_type', 'unit_id', 'brand_id',
                    'category_id', 'sub_category_id', 'tax', 'tax_type', 'enable_stock',
                    'alert_quantity', 'is_inactive', 'created_at'],
                'filters' => ['type', 'category_id', 'brand_id', 'unit_id', 'enable_stock', 'is_inactive', 'sku'],
                'search' => ['name', 'sku'],
                'order' => 'id',
                'writer' => Writers\ProductWriter::class,
            ],

            'variations' => [
                'label' => 'Product variations, with prices',
                'table' => 'variations',
                'business_key' => null,
                'scope' => 'variations',
                'columns' => ['id', 'product_id', 'name', 'sub_sku', 'default_purchase_price',
                    'dpp_inc_tax', 'profit_percent', 'default_sell_price', 'sell_price_inc_tax'],
                'filters' => ['product_id', 'sub_sku'],
                'search' => ['name', 'sub_sku'],
                'order' => 'id',
                'writer' => null,
            ],

            'sells' => [
                'label' => 'Sales invoices',
                'table' => 'transactions',
                'business_key' => 'business_id',
                'fixed' => ['type' => 'sell'],
                'columns' => ['id', 'invoice_no', 'ref_no', 'contact_id', 'location_id', 'status',
                    'payment_status', 'transaction_date', 'total_before_tax', 'tax_amount',
                    'discount_amount', 'shipping_charges', 'final_total', 'additional_notes',
                    'created_by', 'created_at'],
                'filters' => ['status', 'payment_status', 'contact_id', 'location_id', 'invoice_no'],
                'search' => ['invoice_no', 'ref_no'],
                'order' => 'transaction_date',
                'writer' => Writers\SellWriter::class,
            ],

            'purchases' => [
                'label' => 'Purchase invoices',
                'table' => 'transactions',
                'business_key' => 'business_id',
                'fixed' => ['type' => 'purchase'],
                'columns' => ['id', 'ref_no', 'contact_id', 'location_id', 'status', 'payment_status',
                    'transaction_date', 'total_before_tax', 'tax_amount', 'discount_amount',
                    'final_total', 'created_by', 'created_at'],
                'filters' => ['status', 'payment_status', 'contact_id', 'location_id', 'ref_no'],
                'search' => ['ref_no'],
                'order' => 'transaction_date',
                'writer' => null,
            ],

            'expenses' => [
                'label' => 'Expenses',
                'table' => 'transactions',
                'business_key' => 'business_id',
                'fixed' => ['type' => 'expense'],
                'columns' => ['id', 'ref_no', 'expense_category_id', 'expense_for', 'contact_id',
                    'location_id', 'payment_status', 'transaction_date', 'final_total',
                    'additional_notes', 'created_by', 'created_at'],
                'filters' => ['expense_category_id', 'payment_status', 'location_id', 'contact_id'],
                'search' => ['ref_no', 'additional_notes'],
                'order' => 'transaction_date',
                'writer' => Writers\ExpenseWriter::class,
            ],

            'sell_lines' => [
                'label' => 'Line items on sales invoices',
                'table' => 'transaction_sell_lines',
                'business_key' => null,
                'scope' => 'transaction_lines',
                'columns' => ['id', 'transaction_id', 'product_id', 'variation_id', 'quantity',
                    'quantity_returned', 'unit_price_before_discount', 'unit_price',
                    'unit_price_inc_tax', 'item_tax', 'tax_id', 'line_discount_type',
                    'line_discount_amount', 'sell_line_note'],
                'filters' => ['transaction_id', 'product_id', 'variation_id'],
                'search' => [],
                'order' => 'id',
                'writer' => null,
            ],

            'payments' => [
                'label' => 'Payments received and made',
                'table' => 'transaction_payments',
                'business_key' => 'business_id',
                'columns' => ['id', 'transaction_id', 'payment_ref_no', 'amount', 'method',
                    'paid_on', 'is_return', 'account_id', 'note', 'created_by', 'created_at'],
                'filters' => ['transaction_id', 'method', 'is_return', 'account_id'],
                'search' => ['payment_ref_no', 'note'],
                'order' => 'paid_on',
                'writer' => Writers\PaymentWriter::class,
            ],

            'locations' => [
                'label' => 'Business locations',
                'table' => 'business_locations',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'location_id', 'landmark', 'city', 'state', 'country',
                    'zip_code', 'mobile', 'email', 'is_active'],
                'filters' => ['is_active', 'city', 'state'],
                'search' => ['name', 'city'],
                'order' => 'id',
                'writer' => null,
            ],

            'categories' => [
                'label' => 'Product categories',
                'table' => 'categories',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'short_code', 'parent_id', 'category_type', 'description'],
                'filters' => ['parent_id', 'category_type'],
                'search' => ['name', 'short_code'],
                'order' => 'name',
                'writer' => null,
            ],

            'brands' => [
                'label' => 'Brands',
                'table' => 'brands',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'description'],
                'filters' => [],
                'search' => ['name'],
                'order' => 'name',
                'writer' => null,
            ],

            'units' => [
                'label' => 'Units of measure',
                'table' => 'units',
                'business_key' => 'business_id',
                'columns' => ['id', 'actual_name', 'short_name', 'allow_decimal', 'base_unit_id'],
                'filters' => ['base_unit_id'],
                'search' => ['actual_name', 'short_name'],
                'order' => 'actual_name',
                'writer' => null,
            ],

            'tax_rates' => [
                'label' => 'Tax rates',
                'table' => 'tax_rates',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'amount', 'is_tax_group'],
                'filters' => ['is_tax_group'],
                'search' => ['name'],
                'order' => 'name',
                'writer' => null,
            ],

            'expense_categories' => [
                'label' => 'Expense categories',
                'table' => 'expense_categories',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'code'],
                'filters' => [],
                'search' => ['name', 'code'],
                'order' => 'name',
                'writer' => null,
            ],

            'stock' => [
                'label' => 'Stock on hand, per variation per location',
                'table' => 'variation_location_details',
                'business_key' => null,
                'scope' => 'stock',
                'columns' => ['id', 'product_id', 'variation_id', 'location_id', 'qty_available'],
                'filters' => ['product_id', 'variation_id', 'location_id'],
                'search' => [],
                'order' => 'id',
                'writer' => null,
            ],

            'accounts' => [
                'label' => 'Chart of accounts',
                'table' => 'accounting_accounts',
                'business_key' => 'business_id',
                'columns' => ['id', 'name', 'account_primary_type', 'account_sub_type_id',
                    'gl_code', 'detail_type_id', 'parent_account_id', 'status', 'created_at'],
                'filters' => ['account_primary_type', 'status', 'gl_code', 'parent_account_id'],
                'search' => ['name', 'gl_code'],
                'order' => 'name',
                'writer' => null,
            ],

            'ledger' => [
                'label' => 'Ledger entries (accounting_accounts_transactions)',
                'table' => 'accounting_accounts_transactions',
                'business_key' => null,
                'scope' => 'ledger',
                'columns' => ['id', 'accounting_account_id', 'type', 'sub_type', 'amount',
                    'operation_date', 'transaction_id', 'transaction_payment_id', 'note',
                    'created_by', 'created_at'],
                'filters' => ['accounting_account_id', 'type', 'sub_type', 'transaction_id'],
                'search' => ['note'],
                'order' => 'operation_date',
                'writer' => Writers\JournalWriter::class,
            ],

            'users' => [
                'label' => 'Users in this business (no credentials)',
                'table' => 'users',
                'business_key' => 'business_id',
                /* Deliberately not: password, remember_token, api_token,
                   or anything else that would let a read token become a
                   way in. */
                'columns' => ['id', 'user_type', 'surname', 'first_name', 'last_name', 'username',
                    'email', 'contact_no', 'status', 'allow_login', 'created_at'],
                'filters' => ['user_type', 'status', 'allow_login'],
                'search' => ['first_name', 'last_name', 'username', 'email'],
                'order' => 'id',
                'writer' => null,
            ],
        ];
    }

    public static function get($name)
    {
        return self::all()[$name] ?? null;
    }

    public static function names()
    {
        return array_keys(self::all());
    }
}
