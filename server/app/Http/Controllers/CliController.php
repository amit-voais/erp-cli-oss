<?php

namespace App\Http\Controllers;

use App\Cli\ResourceQuery;
use App\Cli\ResourceRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The surface the `erp` command line talks to.
 *
 * Authentication is the API guard the rest of this application already uses,
 * so a CLI token is an ordinary access token and can be revoked the same way.
 * Everything is scoped to the business the token's user belongs to; the
 * business is never taken from the request.
 *
 * Discovery is a first-class part of this rather than documentation: whatever
 * drives the CLI can ask what exists, what a resource holds and what a write
 * expects, and get its answer from the same registry that enforces those
 * rules. Documentation drifts from the code; this cannot.
 */
class CliController extends Controller
{
    private function businessId()
    {
        $id = auth()->user()->business_id ?? null;

        if (! $id) {
            abort(403, 'This token belongs to no business');
        }

        return $id;
    }

    /** What this token can reach. */
    public function resources()
    {
        $out = [];

        foreach (ResourceRegistry::all() as $name => $r) {
            $out[] = [
                'resource' => $name,
                'label' => $r['label'],
                'readable' => true,
                'writable' => ! empty($r['writer']),
                'filters' => $r['filters'],
                'searchable' => ! empty($r['search']),
            ];
        }

        return response()->json([
            'success' => true,
            'business_id' => $this->businessId(),
            'user' => auth()->user()->username,
            'resources' => $out,
        ]);
    }

    /** What one resource holds, and what writing to it expects. */
    public function schema($resource)
    {
        $r = ResourceRegistry::get($resource);

        if (! $r) {
            return $this->unknown($resource);
        }

        $out = [
            'resource' => $resource,
            'label' => $r['label'],
            'columns' => $r['columns'],
            'filters' => $r['filters'],
            'search' => $r['search'],
            'default_order' => $r['order'],
            'writable' => ! empty($r['writer']),
        ];

        if (! empty($r['writer']) && method_exists($r['writer'], 'describe')) {
            $out['write'] = $r['writer']::describe();
        }

        return response()->json(['success' => true] + $out);
    }

    public function list(Request $request, $resource)
    {
        if (! ResourceRegistry::get($resource)) {
            return $this->unknown($resource);
        }

        try {
            $filters = $request->get('filters', []);

            // Filters arrive as JSON from the CLI and as an array from a form.
            if (is_string($filters)) {
                $filters = json_decode($filters, true) ?: [];
            }

            return response()->json(['success' => true] + ResourceQuery::list(
                $resource,
                $this->businessId(),
                [
                    'filters' => $filters,
                    'search' => $request->get('search'),
                    'from' => $request->get('from'),
                    'to' => $request->get('to'),
                    'limit' => $request->get('limit', 100),
                    'offset' => $request->get('offset', 0),
                    'desc' => $request->boolean('desc', true),
                ]
            ));
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function show($resource, $id)
    {
        if (! ResourceRegistry::get($resource)) {
            return $this->unknown($resource);
        }

        $row = ResourceQuery::get($resource, $this->businessId(), $id);

        return $row
            ? response()->json(['success' => true, 'row' => $row])
            : response()->json(['success' => false, 'message' => 'Not found in this business'], 404);
    }

    /**
     * Create or update, through the resource's own writer.
     *
     * Nothing is written unless the caller asks for it. A dry run performs
     * every check the real thing performs and returns what it would have
     * done, which is the difference between work that can be reviewed before
     * it lands and work that can only be discovered afterwards.
     */
    public function write(Request $request, $resource, $action = 'create')
    {
        $r = ResourceRegistry::get($resource);

        if (! $r) {
            return $this->unknown($resource);
        }

        if (empty($r['writer'])) {
            $writable = array_keys(array_filter(
                ResourceRegistry::all(), fn ($x) => ! empty($x['writer'])
            ));

            return response()->json([
                'success' => false,
                'message' => $resource.' is read-only. Writable: '.implode(', ', $writable),
            ], 422);
        }

        if (! in_array($action, ['create', 'update']) || ! method_exists($r['writer'], $action)) {
            return response()->json(['success' => false, 'message' => 'Unsupported action: '.$action], 422);
        }

        $input = $request->get('data', []);

        if (is_string($input)) {
            $input = json_decode($input, true) ?: [];
        }

        $commit = $request->boolean('commit');
        $input['commit'] = $commit;

        try {
            if ($commit) {
                $result = DB::transaction(
                    fn () => $r['writer']::$action($input, $this->businessId(), auth()->id())
                );
            } else {
                /* A dry run must be unable to write, whatever the writer does
                   with the commit flag. Each writer is asked to preview, and
                   the call is wrapped in a transaction that is rolled back
                   either way, so a writer that ignores the flag still leaves
                   nothing behind. Auto-increment ids are consumed by the
                   rollback; a gap in the numbering is the price of the
                   guarantee. */
                DB::beginTransaction();

                try {
                    $result = $r['writer']::$action($input, $this->businessId(), auth()->id());
                } finally {
                    DB::rollBack();
                }
            }

            /* Every committed write is recorded with who made it and from
               where. A token that turns out to have been misused has to leave
               a trail that does not depend on the caller having kept one. */
            if ($commit) {
                Log::info('CLI write', [
                    'user' => auth()->id(),
                    'business' => $this->businessId(),
                    'resource' => $resource,
                    'action' => $action,
                    'ip' => $request->ip(),
                ]);
            }

            return response()->json([
                'success' => true,
                'committed' => $commit,
                'resource' => $resource,
                'action' => $action,
                'result' => $result,
            ]);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            Log::error('CLI write failed', ['resource' => $resource, 'error' => $e->getMessage()]);

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /** Whether the ledger balances, and where it does not. */
    public function trialBalance(Request $request)
    {
        $business_id = $this->businessId();

        $rows = DB::table('accounting_accounts_transactions as t')
            ->join('accounting_accounts as a', 'a.id', '=', 't.accounting_account_id')
            ->where('a.business_id', $business_id)
            ->when($request->get('from'), fn ($q, $v) => $q->whereDate('t.operation_date', '>=', $v))
            ->when($request->get('to'), fn ($q, $v) => $q->whereDate('t.operation_date', '<=', $v))
            ->groupBy('a.id', 'a.name', 'a.gl_code', 'a.account_primary_type')
            ->selectRaw('a.id, a.name, a.gl_code, a.account_primary_type')
            ->selectRaw("COALESCE(SUM(CASE WHEN t.type = 'debit' THEN t.amount ELSE 0 END), 0) as debit")
            ->selectRaw("COALESCE(SUM(CASE WHEN t.type = 'credit' THEN t.amount ELSE 0 END), 0) as credit")
            ->orderBy('a.name')
            ->get();

        $debit = round($rows->sum(fn ($r) => (float) $r->debit), 2);
        $credit = round($rows->sum(fn ($r) => (float) $r->credit), 2);

        return response()->json([
            'success' => true,
            'business_id' => $business_id,
            'accounts' => $rows,
            'debit_total' => $debit,
            'credit_total' => $credit,
            'balanced' => round($debit * 100) === round($credit * 100),
            'difference' => round($debit - $credit, 2),
        ]);
    }

    /** Who this token is, so a caller can check before writing anything. */
    public function whoami()
    {
        $user = auth()->user();

        return response()->json([
            'success' => true,
            'user_id' => $user->id,
            'username' => $user->username,
            'name' => trim($user->first_name.' '.$user->last_name),
            'business_id' => $user->business_id,
            'business' => \App\Business::where('id', $user->business_id)->value('name'),
        ]);
    }

    private function unknown($resource)
    {
        return response()->json([
            'success' => false,
            'message' => 'Unknown resource: '.$resource,
            'available' => ResourceRegistry::names(),
        ], 404);
    }
}
