<?php

namespace App\Cli;

use Illuminate\Support\Facades\DB;

/**
 * Reads a registered resource, always scoped to one business.
 *
 * The scoping is the security boundary and it is applied here rather than
 * being left to each caller: a token belongs to a business, and there is no
 * code path through this class that returns a row belonging to another one.
 * Resources without their own business_id column are scoped by joining to
 * something that has one, which is why an unscopable resource cannot be
 * registered at all.
 */
class ResourceQuery
{
    public static function base($resource, $business_id)
    {
        $r = ResourceRegistry::get($resource);

        if (! $r) {
            throw new \InvalidArgumentException('Unknown resource: '.$resource);
        }

        $q = DB::table($r['table']);

        if (! empty($r['business_key'])) {
            $q->where($r['table'].'.'.$r['business_key'], $business_id);
        } else {
            self::scopeIndirectly($q, $r, $business_id);
        }

        // A resource that shares a table with others (transactions) is pinned.
        foreach ($r['fixed'] ?? [] as $column => $value) {
            $q->where($r['table'].'.'.$column, $value);
        }

        if (in_array('deleted_at', self::tableColumns($r['table']))) {
            $q->whereNull($r['table'].'.deleted_at');
        }

        return $q;
    }

    /**
     * Rows with no business_id of their own borrow one from their parent.
     *
     * Each of these is a join whose only purpose is the where clause; without
     * it these tables would be readable across every business on the system.
     */
    private static function scopeIndirectly($q, array $r, $business_id)
    {
        switch ($r['scope'] ?? '') {
            case 'variations':
                $q->join('products as _p', '_p.id', '=', $r['table'].'.product_id')
                  ->where('_p.business_id', $business_id);
                break;

            case 'transaction_lines':
                $q->join('transactions as _t', '_t.id', '=', $r['table'].'.transaction_id')
                  ->where('_t.business_id', $business_id);
                break;

            case 'stock':
                $q->join('products as _p', '_p.id', '=', $r['table'].'.product_id')
                  ->where('_p.business_id', $business_id);
                break;

            case 'ledger':
                $q->join('accounting_accounts as _a', '_a.id', '=', $r['table'].'.accounting_account_id')
                  ->where('_a.business_id', $business_id);
                break;

            default:
                /* Refusing is the only safe default. A resource that reaches
                   here has no way to tell one business from another, and
                   returning everything would be worse than returning nothing. */
                throw new \RuntimeException('Resource '.$r['table'].' has no business scope');
        }
    }

    /** A page of rows, with the filters and search the registry allows. */
    public static function list($resource, $business_id, array $params = [])
    {
        $r = ResourceRegistry::get($resource);
        $q = self::base($resource, $business_id);

        foreach ($params['filters'] ?? [] as $column => $value) {
            if (! in_array($column, $r['filters'])) {
                throw new \InvalidArgumentException(
                    'Cannot filter '.$resource.' on '.$column.'. Allowed: '.implode(', ', $r['filters'])
                );
            }

            is_array($value)
                ? $q->whereIn($r['table'].'.'.$column, $value)
                : $q->where($r['table'].'.'.$column, $value);
        }

        if (! empty($params['search']) && ! empty($r['search'])) {
            $term = '%'.$params['search'].'%';
            $q->where(function ($w) use ($r, $term) {
                foreach ($r['search'] as $column) {
                    $w->orWhere($r['table'].'.'.$column, 'like', $term);
                }
            });
        }

        // Date windows are asked for often enough to be worth having built in.
        if (! empty($params['from']) || ! empty($params['to'])) {
            $column = self::dateColumn($r);

            if ($column) {
                if (! empty($params['from'])) {
                    $q->whereDate($r['table'].'.'.$column, '>=', $params['from']);
                }
                if (! empty($params['to'])) {
                    $q->whereDate($r['table'].'.'.$column, '<=', $params['to']);
                }
            }
        }

        $total = (clone $q)->count();

        $limit = min(1000, max(1, (int) ($params['limit'] ?? 100)));
        $offset = max(0, (int) ($params['offset'] ?? 0));

        $rows = $q->orderBy($r['table'].'.'.$r['order'], $params['desc'] ?? true ? 'desc' : 'asc')
            ->offset($offset)
            ->limit($limit)
            ->get(array_map(fn ($c) => $r['table'].'.'.$c, $r['columns']));

        return [
            'resource' => $resource,
            'total' => $total,
            'offset' => $offset,
            'limit' => $limit,
            'returned' => $rows->count(),
            'rows' => $rows,
        ];
    }

    public static function get($resource, $business_id, $id)
    {
        $r = ResourceRegistry::get($resource);

        return self::base($resource, $business_id)
            ->where($r['table'].'.id', $id)
            ->first(array_map(fn ($c) => $r['table'].'.'.$c, $r['columns']));
    }

    private static function dateColumn(array $r)
    {
        foreach (['transaction_date', 'paid_on', 'operation_date', 'created_at'] as $c) {
            if (in_array($c, $r['columns'])) {
                return $c;
            }
        }

        return null;
    }

    private static $columnCache = [];

    private static function tableColumns($table)
    {
        if (! isset(self::$columnCache[$table])) {
            self::$columnCache[$table] = \Schema::getColumnListing($table);
        }

        return self::$columnCache[$table];
    }
}
