"""erp login through the browser, against a stand-in ERP on this machine.   python3 tests/cli/test_erp_login.py

No real browser is opened and no real keychain is touched: BROWSER names a stand-in that only
notes the address it was given, and keyring, where a test wants one, is a stand-in on PYTHONPATH
that keeps what it is given in a file of its own.
"""

import base64
import hashlib
import http.server
import json
import os
import secrets
import socket
import stat
import subprocess
import sys
import tempfile
import threading
import time
import unittest
import urllib.error
import urllib.parse
import urllib.request

ERP = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", "bin", "erp"))
CLIENT = 9

BROWSER = """import sys
open(sys.argv[2], "w").write(sys.argv[1])
"""

KEYRING = """import json, os
PATH = os.environ["FAKE_KEYRING"]
def _all():
    try:
        with open(PATH) as fh:
            return json.load(fh)
    except FileNotFoundError:
        return {}
def _keep(found):
    with open(PATH, "w") as fh:
        json.dump(found, fh)
def get_password(service, name):
    return _all().get(service + "/" + name)
def set_password(service, name, value):
    found = _all(); found[service + "/" + name] = value; _keep(found)
def delete_password(service, name):
    found = _all(); found.pop(service + "/" + name, None); _keep(found)
"""


def challenge_of(verifier):
    return base64.urlsafe_b64encode(hashlib.sha256(verifier.encode()).digest()).rstrip(b"=").decode()


class Erp(http.server.BaseHTTPRequestHandler):
    """An ERP with Login with Hidrogen: the open apps answer, codes with PKCE, and refresh tokens
    that are good once."""

    def log_message(self, *a):
        pass

    def do_GET(self):
        self.answer(None)

    def do_POST(self):
        self.answer(dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode())))

    def answer(self, form):
        s, path = self.server, self.path.split("?")[0]
        token = (self.headers["Authorization"] or "").replace("Bearer ", "")
        s.seen.append((path, token, form))
        if path == "/api/cli/v1/apps":
            return self.send(200, {"apps": s.apps, "authorize_url": "https://elsewhere.test/oauth/authorize",
                                   "token_url": "https://elsewhere.test/oauth/token", "scopes": ["app", "read", "write"]})
        if path == "/oauth/token":
            return self.token(form)
        if path.startswith("/api/cli/v1/"):
            if token in s.tokens and form is not None and "write" not in s.tokens[token].get("scopes", ["write"]):
                need = "write:" + ":".join(path.split("/")[-2:])
                return self.send(403, {"success": False, "missing": {"scope": [need]}, "message":
                                       f"This connection allows only looking ({need} needs look and work). "
                                       "Connect the app again and choose look and work."})
            if token in s.tokens:
                return self.send(200, {"success": True, **s.tokens[token]})
            return self.send(401, {"message": "Unauthenticated."})
        self.send(404, {"message": "Not found"})

    def token(self, form):
        s = self.server
        if getattr(Erp, "token_status", None):
            return self.send(Erp.token_status, {"message": "Too Many Attempts."})
        if form.get("client_id") != str(CLIENT):
            return self.send(401, {"error": "invalid_client"})
        if form.get("grant_type") == "authorization_code":
            code = s.codes.pop(form.get("code"), None)
            if not code or code["redirect_uri"] != form.get("redirect_uri") or code["challenge"] != challenge_of(form.get("code_verifier", "")):
                return self.send(400, {"error": "invalid_grant"})
            return self.send(200, self.issue(code["scope"]))
        if form.get("grant_type") == "refresh_token":
            scope = s.refresh.pop(form.get("refresh_token"), None)
            if scope is None:
                return self.send(401, {"error": "invalid_request", "message": "The refresh token is invalid."})
            return self.send(200, self.issue(scope))
        self.send(400, {"error": "unsupported_grant_type"})

    def issue(self, scope):
        s = self.server
        access, refresh = "acc-" + secrets.token_hex(8), "ref-" + secrets.token_hex(8)
        s.tokens[access] = {"username": "neel", "business": "Shop", "business_id": 79, "scopes": scope.split()}
        s.refresh[refresh] = scope
        return {"token_type": "Bearer", "expires_in": 86400, "access_token": access, "refresh_token": refresh}

    def send(self, status, body):
        raw = json.dumps(body).encode()
        self.send_response(status)
        self.send_header("Content-Type", "application/json")
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)


class LoginTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.path = os.path.join(self.dir.name, ".config", "erp", "config.json")
        self.opened = os.path.join(self.dir.name, "opened.txt")
        self.browser = self.file("browser.py", BROWSER)
        self.shelf = os.path.join(self.dir.name, "keychain.json")

        self.erp_server = self.start_erp()

    def start_erp(self):
        s = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Erp)
        s.apps, s.seen, s.codes, s.tokens, s.refresh = {"erp_cli": CLIENT, "hisai_desktop": 3}, [], {}, {}, {}
        s.url = f"http://127.0.0.1:{s.server_port}"
        threading.Thread(target=s.serve_forever, kwargs={"poll_interval": 0.02}, daemon=True).start()
        self.addCleanup(lambda: (s.shutdown(), s.server_close()))
        return s

    def file(self, name, text):
        path = os.path.join(self.dir.name, name)
        os.makedirs(os.path.dirname(path), exist_ok=True)
        with open(path, "w") as fh:
            fh.write(text)
        return path

    def keyring(self, present):
        """A keyring module that keeps things in a file here, or one that cannot be imported."""
        where = os.path.join(self.dir.name, "with-keyring" if present else "without-keyring")
        self.file(os.path.join(where, "keyring.py"), KEYRING if present else "raise ImportError('no keyring here')\n")
        return where

    def env(self, keyring=False):
        env = {k: v for k, v in os.environ.items() if not k.startswith("ERP_") and k != "PYTHONPATH"}
        return {**env, "HOME": self.dir.name, "BROWSER": f"{sys.executable} {self.browser} %s {self.opened}",
                "PYTHONPATH": self.keyring(keyring), "FAKE_KEYRING": self.shelf}

    def erp(self, *args, stdin="", keyring=False):
        return subprocess.run([sys.executable, ERP, *args], input=stdin, capture_output=True, text=True,
                              env=self.env(keyring), timeout=60)

    def login(self, *args, approve=True, state=None, deny=False, keyring=False, idle=False, granted=None):
        """erp login, with a person at the browser who allows it. (result, what the browser was sent to,
        what the callback page said)"""
        run = subprocess.Popen([sys.executable, ERP, "login", "--url", self.erp_server.url, *args], stdin=subprocess.DEVNULL,
                               stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True, env=self.env(keyring))
        until = time.time() + 30
        while not os.path.exists(self.opened) and run.poll() is None and time.time() < until:
            time.sleep(0.05)
        asked, page = None, None
        if os.path.exists(self.opened):
            with open(self.opened) as fh:
                asked = urllib.parse.urlsplit(fh.read())
            query = dict(urllib.parse.parse_qsl(asked.query))
            back = {"error": "access_denied", "state": query["state"]} if deny else {"code": "code-" + secrets.token_hex(4),
                                                                                       "state": state or query["state"]}
            if idle:
                # A browser often opens a second connection it never uses, and anything on this
                # machine may knock and say nothing. Neither holds the door shut.
                port = urllib.parse.urlsplit(query["redirect_uri"]).port
                lurker = socket.create_connection(("127.0.0.1", port))
                self.addCleanup(lurker.close)
            if approve and not deny:
                self.erp_server.codes[back["code"]] = {"redirect_uri": query["redirect_uri"], "scope": granted or query["scope"],
                                                       "challenge": query["code_challenge"]}
            try:
                with urllib.request.urlopen(query["redirect_uri"] + "?" + urllib.parse.urlencode(back), timeout=30) as resp:
                    page = resp.read().decode()
            except urllib.error.HTTPError as exc:
                with exc:
                    page = exc.read().decode()
        out, err = run.communicate(timeout=60)
        return subprocess.CompletedProcess(run.args, run.returncode, out, err), asked, page

    def stored(self):
        with open(self.path) as fh:
            return json.load(fh)

    def asked_for(self, path):
        return [(token, form) for p, token, form in self.erp_server.seen if p == path]

    # ── the plan's six ───────────────────────────────────────────────────

    def test_login_opens_the_browser_and_stores_the_tokens(self):
        r, asked, page = self.login("--name", "shop")
        self.assertEqual(0, r.returncode, r.stderr)

        # Sent to this ERP's own authorize page, with PKCE, for the erp command line, look only.
        self.assertEqual(self.erp_server.url + "/oauth/authorize", f"{asked.scheme}://{asked.netloc}{asked.path}")
        query = dict(urllib.parse.parse_qsl(asked.query))
        self.assertEqual({"client_id": str(CLIENT), "response_type": "code", "scope": "app read", "code_challenge_method": "S256"},
                         {k: query[k] for k in ("client_id", "response_type", "scope", "code_challenge_method")})
        redirect = urllib.parse.urlsplit(query["redirect_uri"])
        self.assertEqual(("http", "127.0.0.1", "/callback"), (redirect.scheme, redirect.hostname, redirect.path))
        self.assertGreaterEqual(redirect.port, 1024)
        self.assertGreaterEqual(len(query["state"]), 32)
        self.assertIn(asked.geturl(), r.stderr)                         # to copy, when no browser opened

        # The page says it is done and shows no token; the token went only to this ERP's own /oauth/token.
        self.assertIn("Connected. You can close this tab.", page)
        stored = self.stored()["profiles"]["shop"]
        self.assertNotIn(stored["token"], page)
        self.assertNotIn(stored["refresh_token"], page)
        [(_, form)] = self.asked_for("/oauth/token")
        self.assertEqual(query["redirect_uri"], form["redirect_uri"])
        self.assertEqual(query["code_challenge"], challenge_of(form["code_verifier"]))

        self.assertEqual(self.erp_server.url, stored["base"])
        self.assertIn(stored["token"], self.erp_server.tokens)
        self.assertIn(stored["refresh_token"], self.erp_server.refresh)
        self.assertAlmostEqual(time.time() + 86400, stored["expires_at"], delta=120)
        self.assertEqual("shop", self.stored()["current"])
        self.assertIn("Signed in as neel", r.stdout)
        self.assertNotIn(stored["token"], r.stdout + r.stderr)
        self.assertEqual("neel", json.loads(self.erp("whoami").stdout)["username"])

        # --write asks for look and work.
        os.remove(self.opened)
        r, asked, _ = self.login("--name", "shop", "--write")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertEqual("app read write", dict(urllib.parse.parse_qsl(asked.query))["scope"])
        self.assertEqual(["app", "read", "write"], self.erp_server.tokens[self.stored()["profiles"]["shop"]["token"]]["scopes"])

    def test_a_wrong_state_is_refused_and_nothing_is_saved(self):
        r, _, page = self.login("--name", "shop", state="not-the-one")
        self.assertEqual(1, r.returncode)
        self.assertIn("Nothing was saved", r.stderr)
        self.assertNotIn("Traceback", r.stderr)
        self.assertNotIn("Connected", page)
        self.assertEqual([], self.asked_for("/oauth/token"))            # the code was never spent
        self.assertFalse(os.path.exists(self.path))

    def test_an_expired_token_is_refreshed_once_and_the_call_retried(self):
        self.assertEqual(0, self.login("--name", "shop")[0].returncode)
        old = self.stored()["profiles"]["shop"]
        del self.erp_server.tokens[old["token"]]                         # its day is over

        r = self.erp("whoami")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertEqual("neel", json.loads(r.stdout)["username"])
        [(_, form)] = self.asked_for("/oauth/token")[1:]
        self.assertEqual({"grant_type": "refresh_token", "refresh_token": old["refresh_token"], "client_id": str(CLIENT)}, form)

        new = self.stored()["profiles"]["shop"]
        self.assertNotEqual((old["token"], old["refresh_token"]), (new["token"], new["refresh_token"]))
        calls = [t for p, t, _ in self.erp_server.seen if p == "/api/cli/v1/whoami" and t]
        self.assertEqual([old["token"], new["token"]], calls[-2:])       # the same call, once more, with the new token

        # The next run uses the new one and does not renew again.
        self.assertEqual(0, self.erp("whoami").returncode)
        self.assertEqual(2, len(self.asked_for("/oauth/token")))

    def test_a_refused_refresh_says_to_log_in_again(self):
        self.assertEqual(0, self.login("--name", "shop")[0].returncode)
        self.erp_server.tokens.clear()
        self.erp_server.refresh.clear()                                 # cut on the Connected apps page

        r = self.erp("whoami")
        self.assertEqual(1, r.returncode)
        self.assertIn("Connection ended. Run erp login again.", r.stderr)
        self.assertNotIn("Traceback", r.stderr)
        self.assertEqual(2, len(self.asked_for("/oauth/token")))         # the code, and one refresh

    def test_the_token_flag_keeps_the_paste_path(self):
        self.erp_server.tokens["pasted"] = {"username": "neel", "business": "Shop", "business_id": 79}
        r = self.erp("login", "--url", self.erp_server.url, "--name", "shop", "--token", stdin="pasted\n")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertFalse(os.path.exists(self.opened))
        self.assertEqual([], self.asked_for("/api/cli/v1/apps") + self.asked_for("/oauth/token"))
        self.assertEqual({"base": self.erp_server.url, "token": "pasted"}, self.stored()["profiles"]["shop"])

        # A pasted token that stops working is not renewed: there is nothing to renew it with.
        del self.erp_server.tokens["pasted"]
        r = self.erp("whoami")
        self.assertIn("Token rejected", r.stderr)
        self.assertEqual([], self.asked_for("/oauth/token"))

    def test_without_keyring_the_file_is_private(self):
        r, _, _ = self.login("--name", "shop", keyring=False)
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertEqual(0o600, stat.S_IMODE(os.stat(self.path).st_mode))
        self.assertEqual(0o700, stat.S_IMODE(os.stat(os.path.dirname(self.path)).st_mode))
        warned = [line for line in r.stderr.splitlines() if "keyring" in line]
        self.assertEqual(1, len(warned), r.stderr)
        self.assertIn(self.stored()["profiles"]["shop"]["token"], self.erp_server.tokens)

    # ── and around them ──────────────────────────────────────────────────

    def test_with_keyring_the_tokens_stay_out_of_the_file(self):
        r, _, _ = self.login("--name", "shop", keyring=True)
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertNotIn("keyring", r.stderr)
        with open(self.path) as fh:
            text = fh.read()
        self.assertNotIn("acc-", text)
        self.assertNotIn("ref-", text)
        with open(self.shelf) as fh:
            kept = json.loads(json.load(fh)["erp/shop"])
        self.assertIn(kept["token"], self.erp_server.tokens)

        # Read back from there, and renewed into it.
        del self.erp_server.tokens[kept["token"]]
        self.assertEqual("neel", json.loads(self.erp("whoami", keyring=True).stdout)["username"])
        with open(self.shelf) as fh:
            self.assertNotEqual(kept["token"], json.loads(json.load(fh)["erp/shop"])["token"])

        # Forgetting the profile forgets its tokens too.
        self.assertEqual(0, self.erp("logout", "shop", keyring=True).returncode)
        with open(self.shelf) as fh:
            self.assertEqual({}, json.load(fh))

    def test_saying_no_in_the_browser_saves_nothing(self):
        r, _, page = self.login("--name", "shop", deny=True)
        self.assertEqual(1, r.returncode)
        self.assertIn("not connected", r.stderr)
        self.assertIn("Nothing was saved", r.stderr)
        self.assertNotIn("Connected.", page)
        self.assertFalse(os.path.exists(self.path))

    def test_an_erp_without_the_app_asks_for_a_token(self):
        self.erp_server.apps = {}                                       # erp:apps sync was never run there
        # With nothing piped in, erp says why it wants a token, and asks for one.
        r = self.erp("login", "--url", self.erp_server.url, "--name", "shop", stdin="")
        self.assertEqual(1, r.returncode)
        self.assertIn("erp:apps sync", r.stderr)
        self.assertIn("No token given", r.stderr)
        self.assertFalse(os.path.exists(self.opened))
        self.assertFalse(os.path.exists(self.path))

    def test_a_piped_token_is_taken_without_the_flag(self):
        # As docs/cli/USING.md has long shown:  erp login --url X --name shop < token.txt
        self.erp_server.tokens["pasted"] = {"username": "neel", "business": "Shop", "business_id": 79}
        started = time.time()
        r = self.erp("login", "--url", self.erp_server.url, "--name", "shop", stdin="pasted\n")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertLess(time.time() - started, 20)
        self.assertFalse(os.path.exists(self.opened))
        self.assertEqual([], self.asked_for("/oauth/token"))
        self.assertEqual({"base": self.erp_server.url, "token": "pasted"}, self.stored()["profiles"]["shop"])

        # With --write it is refused at once, as --token --write is.
        r = self.erp("login", "--url", self.erp_server.url, "--name", "other", "--write", stdin="pasted\n")
        self.assertEqual(1, r.returncode)
        self.assertIn("--write is for signing in through the browser", r.stderr)
        self.assertNotIn("other", self.stored()["profiles"])

    def test_nothing_on_standard_input_still_signs_in_through_the_browser(self):
        # A program that starts erp login with nothing to read (stdin at its end) gets the browser.
        r, asked, _ = self.login("--name", "shop")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertIsNotNone(asked)

    def test_the_choice_on_the_page_is_named_and_what_was_allowed_is_said(self):
        # The page starts on Only look even for --write; erp says so while it waits, and after
        # says what the person allowed.
        r, _, _ = self.login("--name", "shop", "--write", granted="app read")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertIn('pick "Look and work"', r.stderr)
        self.assertIn("This connection may only look", r.stdout)
        self.assertIn("erp login --write", r.stdout)

        os.remove(self.opened)
        r, _, _ = self.login("--name", "shop", "--write")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertIn("This connection may look and work", r.stdout)

        os.remove(self.opened)
        r, _, _ = self.login("--name", "shop")
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertNotIn('pick "Look and work"', r.stderr)
        self.assertIn("This connection may only look", r.stdout)

    def test_a_refused_write_names_erp_login_write(self):
        self.assertEqual(0, self.login("--name", "shop")[0].returncode)
        r = self.erp("create", "things", "--data", "-", "--commit", stdin='{"name": "x"}')
        self.assertEqual(1, r.returncode)
        self.assertIn("allows only looking", r.stderr)
        self.assertIn("erp login --write", r.stderr)
        self.assertNotIn("Traceback", r.stderr)

    def test_a_connection_that_says_nothing_does_not_hold_up_the_sign_in(self):
        r, _, page = self.login("--name", "shop", idle=True)
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertIn("Connected. You can close this tab.", page)

    def test_a_busy_erp_is_not_taken_for_an_ended_connection(self):
        self.assertEqual(0, self.login("--name", "shop")[0].returncode)
        kept = self.stored()["profiles"]["shop"]
        del self.erp_server.tokens[kept["token"]]
        self.erp_server.refresh = {}
        Erp.token_status = 429
        self.addCleanup(lambda: delattr(Erp, "token_status"))
        r = self.erp("whoami")
        self.assertEqual(1, r.returncode)
        self.assertNotIn("Connection ended", r.stderr)
        self.assertIn("Try again in a moment", r.stderr)

    def test_set_url_keeping_the_token_keeps_the_refresh_token_too(self):
        self.assertEqual(0, self.login("--name", "shop", keyring=True)[0].returncode)
        moved = self.start_erp()                                         # the same ERP at another address
        moved.tokens, moved.refresh = self.erp_server.tokens, self.erp_server.refresh
        self.assertEqual(0, self.erp("set-url", moved.url, "--keep-token", keyring=True).returncode)
        with open(self.shelf) as fh:
            kept = json.loads(json.load(fh)["erp/shop"])
        self.assertEqual(moved.url, self.stored()["profiles"]["shop"]["base"])

        del moved.tokens[kept["token"]]
        r = self.erp("whoami", keyring=True)
        self.assertEqual(0, r.returncode, r.stderr)
        self.assertEqual(1, len([f for p, _, f in moved.seen if p == "/oauth/token"]))   # renewed at the new address
        self.assertEqual(1, len(self.asked_for("/oauth/token")))                          # and not at the old one

    def test_two_runs_that_find_the_token_expired_renew_it_once(self):
        self.assertEqual(0, self.login("--name", "shop")[0].returncode)
        del self.erp_server.tokens[self.stored()["profiles"]["shop"]["token"]]
        runs = [subprocess.Popen([sys.executable, ERP, "whoami"], stdout=subprocess.DEVNULL, stderr=subprocess.PIPE,
                                 env=self.env()) for _ in range(4)]
        self.assertEqual([0] * 4, [p.wait(30) for p in runs], [p.stderr.read() for p in runs])
        for p in runs:
            p.stderr.close()
        self.assertEqual(2, len(self.asked_for("/oauth/token")))         # the code, and one refresh between them


if __name__ == "__main__":
    unittest.main()
