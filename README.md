# erp

A command line for UltimatePOS-based ERPs. Read your data, raise invoices,
record payments and post journal entries — from a shell, a script, or an AI
agent.

Two halves:

- `bin/erp` — the client. One Python file, standard library only.
- `server/` — files you drop into your ERP to give it something to talk to.

## Why

The screens are built for people. Anything that is not a person — a script, a
scheduled job, an agent doing the books — has to either drive a browser or
write to the database directly. Driving a browser is brittle; writing to the
database directly is worse, because an invoice inserted straight into
`transactions` has no invoice number from your scheme, no tax, no stock
movement and no payment status. It looks right in a list and is wrong in every
report, quietly.

So writes here go through the application's own code. What the POS screen calls,
this calls.

## Install the client

```bash
git clone https://github.com/<owner>/erp-cli.git
cd erp-cli && ./install.sh
```

Requires `python3`. Nothing else.

## Install the server side

Copy `server/app/` over your ERP's `app/`, keeping the directory structure:

```
app/Cli/ResourceRegistry.php
app/Cli/ResourceQuery.php
app/Cli/Writers/*.php
app/Http/Controllers/CliController.php
app/Console/Commands/CliToken.php
app/Console/Commands/CliCheck.php
```

Add the routes to `routes/api.php`:

```php
Route::middleware(['auth:api', 'throttle:120,1'])->prefix('cli/v1')->group(function () {
    Route::get('whoami', [App\Http\Controllers\CliController::class, 'whoami']);
    Route::get('resources', [App\Http\Controllers\CliController::class, 'resources']);
    Route::get('schema/{resource}', [App\Http\Controllers\CliController::class, 'schema']);
    Route::get('list/{resource}', [App\Http\Controllers\CliController::class, 'list']);
    Route::get('get/{resource}/{id}', [App\Http\Controllers\CliController::class, 'show']);
    Route::post('write/{resource}/{action?}', [App\Http\Controllers\CliController::class, 'write']);
    Route::get('accounting/trial-balance', [App\Http\Controllers\CliController::class, 'trialBalance']);
});
```

Then check the registry against your own schema — column names differ between
versions, and this tells you before your users find out:

```bash
php artisan erp:check --business=1
```

## Get a token

Issuing needs a shell on the ERP server, deliberately: the one thing that must
never be obtainable over the network is a new way in over the network.

```bash
php artisan erp:token issue --user=<username> --days=90
php artisan erp:token list
php artisan erp:token revoke --id=<id>
```

The token is an ordinary Passport access token belonging to one user in one
business. It can reach exactly what that person can, and nothing in another
business. It is shown once.

```bash
erp login      # paste it; stored 0600 in ~/.config/erp/config.json
erp whoami
```

## Use it

Discovery is a command, not a document, so it cannot go stale:

```bash
erp resources          # what exists, and what is writable
erp schema sells       # columns, filters, and what a write expects
```

Reading:

```bash
erp list sells --filter payment_status=due --limit 50
erp list contacts --search "acme" --columns id,name,mobile
erp list payments --from 2026-04-01 --to 2026-09-30
erp get sells 2183
```

Output is JSON whenever it is piped, so `erp ... | jq` works without `--json`.

Writing — **nothing happens without `--commit`**:

```bash
erp create sells --data '{
  "contact_id": 811,
  "location_id": 1,
  "items": [{"variation_id": 42, "quantity": 2, "unit_price": 5000}],
  "payment": {"amount": 4000, "method": "bank_transfer"}
}'
```

That prices the whole invoice and shows you what would happen. Add `--commit`
when you have read it.

## What it can reach

Reads: contacts, products, variations, sells, purchases, expenses, sell_lines,
payments, locations, categories, brands, units, tax_rates, expense_categories,
stock, accounts, ledger, users.

Writes: contacts, products, sells, expenses, payments, ledger.

Everything else is read-only because writing it correctly means going through
code that does not exist here yet. `erp resources` marks which is which.

## How it is kept safe

- **Scoped, not filtered.** Every query is scoped to the token owner's
  business inside the controller. The business is never read from the request.
  A resource with no business column of its own is scoped by a join, or it
  cannot be registered at all.
- **Whitelisted.** Columns and filters are declared per resource. Passwords and
  tokens are not merely unlisted, they are unreachable — and filtering on
  something you cannot read back is rejected too, since that is a way of asking
  about hidden data one answer at a time.
- **Dry run by default.** A dry run runs every check the real thing runs, and
  runs inside a transaction that is rolled back either way — so a writer that
  ignores the flag still leaves nothing behind.
- **Balanced or refused.** A journal entry must balance to the paisa, and every
  account must belong to the posting business.
- **Logged.** Committed writes record who, what and from where.

## Adding a resource

Add an entry to `ResourceRegistry`. Declare the table, how it scopes to a
business, which columns may be read, which may be filtered. That is the whole
of it for reading.

For writing, add a class with `describe()`, `create()` and optionally
`update()`, and point the registry's `writer` at it. Go through your ERP's own
utils — `TransactionUtil`, `ProductUtil`, `ContactUtil` — not the tables. The
existing writers show the shape.

Run `php artisan erp:check` afterwards.

## Licence

MIT for this code. It is written against UltimatePOS, which is separately
licensed — you need your own licence for that.
