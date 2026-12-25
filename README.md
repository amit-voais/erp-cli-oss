# erp

Work your Hidrogen ERP from a terminal, a script, or an AI assistant that can run commands.
Look things up, raise invoices, record payments, run reports: whatever your own login may do
on the screens.

One Python file. Python 3.8 or newer, nothing else to install.

## Install

```bash
git clone https://github.com/amit-voais/erp-cli-oss.git
cd erp-cli-oss && ./install.sh
```

On Windows, run it as `python bin\erp`.

## Sign in

```bash
erp login --url https://app.hidrogen.in
```

Use your own ERP's address. Your browser opens on the ERP's own page: sign in as usual, choose
**Only look** or **Look and work**, and click Allow. Nothing to copy, and `erp` never sees your
password. To end it, open **Connected apps** in the ERP and disconnect.

For a server with no browser, `erp login --url <address> --token` takes a token made by whoever
runs the ERP.

## Use it

```bash
erp whoami
erp resources
erp list contacts --search sharma
erp report profit_loss --param from=2026-04-01 --param to=2026-09-30
erp actions sells
```

**Nothing is written without `--commit`.** Until then you see what would happen.

More in [docs/USING.md](docs/USING.md).

## With an AI assistant

Any assistant that can run a command on your computer can use `erp`. Sign in yourself first, so
the token never goes through the chat, then give the assistant [AGENTS.md](AGENTS.md).

Start with **Only look**. What the assistant reads from your ERP goes to the company that runs
that assistant, so choose one you trust with your business data.

## What is safe, and what is up to you

- There is no address, key or password in this code. Reading it gives nobody access to any ERP.
- Access is your own login's: its role, its business, its locations. Users, passwords, API keys
  and backups cannot be reached.
- Tokens stay on your computer, in the system keychain when Python's `keyring` is installed, or
  else in `~/.config/erp/config.json`, readable only by you. Never share that file or a token.

## Tests

```bash
for t in tests/cli/test_*.py; do python3 "$t"; done
```

They run against a stand-in server on your own machine.

## What this is not

This is the command only. The ERP it talks to is not in this repository. The first version's
server files are in the history; this version needs a newer server than those.

MIT licensed.
