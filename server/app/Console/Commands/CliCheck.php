<?php

namespace App\Console\Commands;

use App\Cli\ResourceQuery;
use App\Cli\ResourceRegistry;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Checks the CLI resource registry against the database it claims to describe.
 *
 * The registry is written by hand, so it drifts: a column gets renamed, a
 * table gains one, and the first anyone hears of it is a 500 in front of
 * whoever was using the CLI. This finds those before they do — every table
 * exists, every column named exists, every filter is a real column, and every
 * resource can actually be scoped to a business.
 *
 * Worth running after any change to the registry or a migration that touches
 * one of these tables.
 */
class CliCheck extends Command
{
    protected $signature = 'erp:check {--business= : also run one real query per resource, as this business}';

    protected $description = 'Verify the CLI resource registry matches the database';

    public function handle()
    {
        $problems = 0;

        foreach (ResourceRegistry::all() as $name => $r) {
            $issues = [];

            if (! Schema::hasTable($r['table'])) {
                $this->line(sprintf('  <fg=red>✗</> %-20s table %s does not exist', $name, $r['table']));
                $problems++;

                continue;
            }

            $actual = Schema::getColumnListing($r['table']);

            foreach ($r['columns'] as $c) {
                if (! in_array($c, $actual)) {
                    $issues[] = 'column '.$c.' not in '.$r['table'];
                }
            }

            foreach ($r['filters'] as $c) {
                if (! in_array($c, $actual)) {
                    $issues[] = 'filter '.$c.' not in '.$r['table'];
                } elseif (! in_array($c, $r['columns'])) {
                    /* Filtering on something the caller cannot read back is a
                       way of asking questions about hidden data one answer at
                       a time. */
                    $issues[] = 'filter '.$c.' is not a readable column';
                }
            }

            foreach ($r['search'] as $c) {
                if (! in_array($c, $actual)) {
                    $issues[] = 'search column '.$c.' not in '.$r['table'];
                }
            }

            if (! in_array($r['order'], $actual)) {
                $issues[] = 'default order '.$r['order'].' not in '.$r['table'];
            }

            if (empty($r['business_key']) && empty($r['scope'])) {
                $issues[] = 'no way to scope this to a business';
            }

            if (! empty($r['business_key']) && ! in_array($r['business_key'], $actual)) {
                $issues[] = 'business key '.$r['business_key'].' not in '.$r['table'];
            }

            if (! empty($r['writer']) && ! class_exists($r['writer'])) {
                $issues[] = 'writer '.$r['writer'].' does not exist';
            }

            // A real query catches what column lists alone cannot — a broken
            // join, an ambiguous name, a scope that throws.
            if ($this->option('business') && empty($issues)) {
                try {
                    ResourceQuery::list($name, (int) $this->option('business'), ['limit' => 1]);
                } catch (\Throwable $e) {
                    $issues[] = 'query failed: '.$e->getMessage();
                }
            }

            if ($issues) {
                $problems += count($issues);
                $this->line(sprintf('  <fg=red>✗</> %-20s %s', $name, array_shift($issues)));
                foreach ($issues as $extra) {
                    $this->line(sprintf('    %-20s %s', '', $extra));
                }
            } else {
                $this->line(sprintf('  <fg=green>✓</> %-20s %d columns, %d filters%s',
                    $name, count($r['columns']), count($r['filters']),
                    ! empty($r['writer']) ? ', writable' : ''));
            }
        }

        $this->newLine();

        if ($problems) {
            $this->error($problems.' problem'.($problems === 1 ? '' : 's').' found.');

            return 1;
        }

        $this->info('Registry matches the database.');

        return 0;
    }
}
