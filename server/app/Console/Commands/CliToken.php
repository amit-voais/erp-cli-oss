<?php

namespace App\Console\Commands;

use App\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;

/**
 * Issues, lists and revokes the tokens the `erp` command line uses.
 *
 * Run on the server, by someone with a shell there. That is deliberate: the
 * one thing that must never be obtainable over the network is the ability to
 * mint a new way in over the network.
 *
 * A token is shown once, at the moment it is created, and is not recoverable
 * afterwards — only its record is kept. Losing one means issuing another and
 * revoking the old, which is the correct outcome.
 */
class CliToken extends Command
{
    protected $signature = 'erp:token
                            {action : issue, list or revoke}
                            {--user= : username or id the token acts as (issue)}
                            {--name=erp-cli : a label, so tokens can be told apart}
                            {--days=90 : how long it lasts}
                            {--id= : token id to revoke}';

    protected $description = 'Issue, list or revoke tokens for the erp command line';

    public function handle()
    {
        switch ($this->argument('action')) {
            case 'issue': return $this->issue();
            case 'list': return $this->list();
            case 'revoke': return $this->revoke();
        }

        $this->error('Action must be issue, list or revoke.');

        return 1;
    }

    private function issue()
    {
        $who = $this->option('user');

        if (! $who) {
            $this->error('Which user should this token act as? Pass --user=<username or id>.');

            return 1;
        }

        $user = is_numeric($who)
            ? User::find($who)
            : User::where('username', $who)->first();

        if (! $user) {
            $this->error('No such user: '.$who);

            return 1;
        }

        if (empty($user->business_id)) {
            $this->error('That user belongs to no business, so a token for them could reach nothing.');

            return 1;
        }

        $business = DB::table('business')->where('id', $user->business_id)->value('name');

        /* Everything the token can do, it does as this person. Saying so
           before issuing it is the last chance to notice it is the wrong
           person — a token for an owner account can reach far more than one
           for a data-entry account. */
        $this->newLine();
        $this->line('  Token will act as: <options=bold>'.$user->username.'</> (user '.$user->id.')');
        $this->line('  Business:          <options=bold>'.$business.'</> (id '.$user->business_id.')');
        $this->line('  Valid for:         '.$this->option('days').' days');
        $this->newLine();

        if (! $this->confirm('Issue it?', true)) {
            return 0;
        }

        /* The lifetime has to be set before the token is minted, because it
           is baked into the JWT itself. Writing expires_at on the row
           afterwards changes only what the listing shows: the guard checks
           the claim inside the token, so a row marked as expiring tomorrow
           would keep working for the Passport default of a year. */
        $days = max(1, (int) $this->option('days'));
        Passport::personalAccessTokensExpireIn(now()->addDays($days));

        $token = $user->createToken($this->option('name'));

        $this->newLine();
        $this->line('  <options=bold>Token — shown once, not recoverable:</>');
        $this->newLine();
        $this->line('  '.$token->accessToken);
        $this->newLine();
        $this->line('  Put it on the machine that runs the CLI:');
        $this->line('    <options=bold>erp login</> and paste it when asked');
        $this->newLine();
        $this->warn('  Anyone holding this can read and write this business\'s data.');
        $this->warn('  Treat it like the password of the account it acts as.');
        $this->newLine();

        return 0;
    }

    private function list()
    {
        $rows = DB::table('oauth_access_tokens as t')
            ->leftJoin('users as u', 'u.id', '=', 't.user_id')
            ->orderByDesc('t.created_at')
            ->limit(40)
            ->get(['t.id', 't.name', 't.revoked', 't.created_at', 't.expires_at',
                'u.username', 'u.business_id']);

        if ($rows->isEmpty()) {
            $this->info('No tokens issued.');

            return 0;
        }

        $this->table(
            ['id', 'name', 'user', 'business', 'state', 'created', 'expires'],
            $rows->map(function ($r) {
                $expired = $r->expires_at && now()->gt($r->expires_at);

                return [
                    substr($r->id, 0, 12).'…',
                    $r->name,
                    $r->username ?? '—',
                    $r->business_id ?? '—',
                    $r->revoked ? 'revoked' : ($expired ? 'expired' : 'active'),
                    substr((string) $r->created_at, 0, 16),
                    substr((string) $r->expires_at, 0, 16),
                ];
            })->all()
        );

        $this->line('  Revoke with: <options=bold>php artisan erp:token revoke --id=<full id></>');

        return 0;
    }

    private function revoke()
    {
        $id = $this->option('id');

        if (! $id) {
            $this->error('Which token? Pass --id=. Run "erp:token list" to see them.');

            return 1;
        }

        // A prefix is enough, since the listing shows a truncated id.
        $matches = DB::table('oauth_access_tokens')->where('id', 'like', $id.'%')->get(['id', 'name']);

        if ($matches->isEmpty()) {
            $this->error('No token matches that id.');

            return 1;
        }

        if ($matches->count() > 1) {
            $this->error('That prefix matches '.$matches->count().' tokens. Use more of the id.');

            return 1;
        }

        DB::table('oauth_access_tokens')->where('id', $matches[0]->id)->update(['revoked' => 1]);

        $this->info('Revoked: '.$matches[0]->name);
        $this->line('  It stops working immediately.');

        return 0;
    }
}
