"""bin/erp: which ERP it talks to, and where a token may go.   python3 tests/cli/test_erp_profiles.py"""

import http.server
import json
import os
import pty
import re
import select
import shutil
import ssl
import stat
import subprocess
import sys
import tempfile
import threading
import time
import unittest

ERP = os.path.abspath(os.path.join(os.path.dirname(__file__), "..", "..", "bin", "erp"))


class Erp(http.server.BaseHTTPRequestHandler):
    """An ERP that takes the tokens it is given, and notes every Authorization header it sees."""

    def log_message(self, *a):
        pass

    def do_GET(self):
        self.answer()

    def do_POST(self):
        self.rfile.read(int(self.headers["Content-Length"]))
        self.answer()

    def answer(self):
        s, token = self.server, (self.headers["Authorization"] or "").replace("Bearer ", "")
        s.seen.append((self.path, token))
        if token and s.during:
            s.during()
        if s.instead and (token or not s.only_signed_in):
            status, headers, body = s.instead
        elif token in s.tokens:
            status, headers = 200, {"Content-Type": "application/json"}
            body = {"success": True, "username": s.tokens[token], "business": "Shop", "business_id": 7, "result": {"id": 1}}
        else:
            status, headers, body = 401, {"Content-Type": "application/json"}, {"message": "Unauthenticated."}
        raw = body.encode() if isinstance(body, str) else json.dumps(body).encode()
        self.send_response(status)
        for k, v in headers.items():
            self.send_header(k, v)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)


class ProfilesTest(unittest.TestCase):
    def setUp(self):
        self.a, self.b = self.server({"tok-a": "asha"}), self.server({"tok-b": "bala"})
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)
        self.path = os.path.join(self.dir.name, ".config", "erp", "config.json")

    def server(self, tokens, tls=None):
        s = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Erp)
        if tls:
            s.socket = tls.wrap_socket(s.socket, server_side=True)
        s.handle_error = lambda *a: None        # a caller that does not trust the certificate hangs up
        s.tokens, s.seen, s.instead, s.only_signed_in, s.during = tokens, [], None, False, None
        s.url = f"{'https' if tls else 'http'}://127.0.0.1:{s.server_port}"
        threading.Thread(target=s.serve_forever, kwargs={"poll_interval": 0.02}, daemon=True).start()
        self.addCleanup(lambda: (s.shutdown(), s.server_close()))
        return s

    def env(self, env):
        return {**{k: v for k, v in os.environ.items() if not k.startswith("ERP_")}, "HOME": self.dir.name, **env}

    def erp(self, *args, stdin="", **env):
        return subprocess.run([sys.executable, ERP, *args], input=stdin, capture_output=True, text=True, env=self.env(env), timeout=60)

    def ok(self, *args, **kw):
        r = self.erp(*args, **kw)
        self.assertEqual(0, r.returncode, r.stderr)
        return r

    def no(self, says, *args, **kw):
        r = self.erp(*args, **kw)
        self.assertEqual(1, r.returncode, r.stdout)
        self.assertIn(says, r.stderr)
        self.assertNotIn("Traceback", r.stderr)
        return r

    def both(self):
        self.ok("login", "--url", self.a.url, "--name", "a", stdin="tok-a\n")
        self.ok("login", "--url", self.b.url, "--name", "b", stdin="tok-b\n")

    def stored(self):
        with open(self.path) as fh:
            return json.load(fh)

    def keep(self, data):
        os.makedirs(os.path.dirname(self.path), exist_ok=True)
        with open(self.path, "w") as fh:
            fh.write(data if isinstance(data, str) else json.dumps(data))

    def tokens_at(self, s):
        return {t for _, t in s.seen if t}

    def user(self, *args, **env):
        return json.loads(self.ok(*args, "whoami", **env).stdout)["username"]

    def terminal(self, *args, typed=None, **env):
        """Runs erp on a terminal of its own and gives back all it showed."""
        pid, fd = pty.fork()
        if pid == 0:
            os.execve(sys.executable, [sys.executable, ERP, *args], self.env(env))
        out, until = b"", time.time() + 30
        while time.time() < until:
            if not select.select([fd], [], [], 0.2)[0]:
                if typed and b"shown): " in out:
                    time.sleep(0.2)
                    while typed:
                        typed = typed[os.write(fd, typed[:400]):]
                continue
            try:
                got = os.read(fd, 4096)
            except OSError:
                break
            if not got:
                break
            out += got
        os.close(fd)
        return os.waitstatus_to_exitcode(os.waitpid(pid, 0)[1]), out.decode()

    # ── profiles ─────────────────────────────────────────────────────────

    def test_two_erps_side_by_side(self):
        self.both()
        self.assertEqual("bala", self.user())                           # the last one signed in to is in use
        self.assertEqual("asha", self.user("--profile", "a"))
        self.assertEqual("asha", self.user(ERP_PROFILE="a"))
        self.assertEqual("bala", self.user("--profile", "b", ERP_PROFILE="a"))
        self.assertEqual("asha", json.loads(self.ok("whoami", "--profile", "a").stdout)["username"])
        self.ok("use", "a")
        who = json.loads(self.ok("whoami").stdout)
        self.assertEqual(("asha", "a", self.a.url), (who["username"], who["profile"], who["address"]))
        self.assertEqual({"tok-a"}, self.tokens_at(self.a))
        self.assertEqual({"tok-b"}, self.tokens_at(self.b))

        r = self.ok("profiles")
        self.assertEqual({"current": "a", "profiles": [{"profile": "a", "address": self.a.url, "in_use": "yes"},
                                                       {"profile": "b", "address": self.b.url, "in_use": ""}]}, json.loads(r.stdout))
        self.assertNotIn("tok-", r.stdout + r.stderr)
        for args in (("use", "c"), ("--profile", "c", "whoami"), ("logout", "c")):
            self.no("No profile called c. There is: a, b", *args)
        self.no("No profile called c", "whoami", ERP_PROFILE="c")

    def test_logging_out_does_not_go_over_to_another_erp(self):
        self.both()
        r = self.ok("logout")
        self.assertIn("revoke", r.stdout)
        self.assertEqual(["a"], list(self.stored()["profiles"]))
        seen = len(self.a.seen)
        self.no("erp use a", "delete", "things", "--id", "1", "--commit")
        self.assertEqual(seen, len(self.a.seen))
        self.ok("use", "a")
        self.ok("logout", "a")
        self.no("erp login", "whoami")
        self.no("No ERP is in use", "logout")

    def test_the_name_comes_from_the_address_when_none_is_given(self):
        self.ok("login", "--url", self.a.url + "/", stdin="tok-a\n")
        name = f"127.0.0.1-{self.a.server_port}"
        self.assertEqual([name], list(self.stored()["profiles"]))
        self.a.tokens = {"tok-new": "asha"}                             # the token ran out: the same profile again
        self.assertIn(f"erp login --name {name}", self.no("Token rejected", "whoami").stderr)
        self.ok("login", stdin="\ntok-new\n")
        self.assertEqual({name: {"base": self.a.url, "token": "tok-new"}}, self.stored()["profiles"])
        self.no("letters, digits", "login", "--url", self.a.url, "--name", "../x")

    def test_a_name_is_not_taken_over_by_another_address(self):
        self.both()
        self.no(f"a is {self.a.url}", "login", "--url", self.b.url, "--name", "a", stdin="tok-b\n")
        self.assertEqual("tok-a", self.stored()["profiles"]["a"]["token"])

    # ── the file ─────────────────────────────────────────────────────────

    def test_the_old_single_configuration_moves_over(self):
        self.keep({"base": self.a.url, "token": "tok-a"})
        os.chmod(self.path, 0o644)
        self.assertEqual("asha", self.user())                           # works as it is, and is closed to others
        self.assertEqual(0o600, stat.S_IMODE(os.stat(self.path).st_mode))
        self.ok("login", "--url", self.b.url, "--name", "b", stdin="tok-b\n")
        self.assertEqual({f"127.0.0.1-{self.a.server_port}": {"base": self.a.url, "token": "tok-a"},
                          "b": {"base": self.b.url, "token": "tok-b"}}, self.stored()["profiles"])
        self.assertEqual("asha", self.user("--profile", f"127.0.0.1-{self.a.server_port}"))

    def test_the_file_is_the_owners_alone_and_nothing_is_left_beside_it(self):
        self.both()
        self.assertEqual(0o600, stat.S_IMODE(os.stat(self.path).st_mode))
        self.assertEqual(0o700, stat.S_IMODE(os.stat(os.path.dirname(self.path)).st_mode))
        self.assertEqual(["config.json", "config.lock"], sorted(os.listdir(os.path.dirname(self.path))))

    def test_a_file_that_cannot_be_understood_is_left_alone(self):
        for text in ("{", "[]", '{"version": 2, "profiles": {"a": 1}}', '{"version": 9, "profiles": {}}'):
            self.keep(text)
            self.no("config.json", "whoami")
            self.no("config.json", "login", "--url", self.a.url, stdin="tok-a\n")
            with open(self.path) as fh:
                self.assertEqual(text, fh.read())

    def test_a_file_with_no_profile_in_use_or_a_strange_one(self):
        self.keep({"version": 2, "profiles": {}})
        self.no("erp login", "whoami")
        self.ok("profiles")
        self.ok("login", "--url", self.a.url, "--name", "a", stdin="tok-a\n")
        self.assertEqual("a", self.stored()["current"])
        self.keep({"version": 2, "current": 5, "profiles": {"a": {"base": self.a.url, "token": "tok-a"}}})
        self.no("config.json is not valid", "whoami")

    def test_a_name_taken_while_a_login_runs_is_not_overwritten(self):
        self.ok("login", "--url", self.b.url, "--name", "x", stdin="tok-b\n")
        self.ok("logout", "x")
        stolen = {"version": 2, "current": "x", "profiles": {"x": {"base": self.b.url, "token": "tok-b"}}}
        self.a.during = lambda: self.keep(stolen)          # another window signs in as x meanwhile
        self.no("while this login ran", "login", "--url", self.a.url, "--name", "x", stdin="tok-a\n")
        self.assertEqual(stolen, self.stored())

    def test_set_url_does_not_undo_a_change_made_meanwhile(self):
        self.ok("login", "--url", self.a.url, "--name", "shop", stdin="tok-a\n")
        moved = {"version": 2, "current": "shop", "profiles": {"shop": {"base": self.a.url + "/x", "token": "tok-z"}}}
        self.b.during = lambda: self.keep(moved)
        self.no("changed by another erp", "set-url", self.b.url, stdin="tok-b\n")
        self.assertEqual(moved, self.stored())

    def test_a_name_cannot_step_out_of_its_place_in_the_address(self):
        self.ok("login", "--url", self.a.url, "--name", "a", stdin="tok-a\n")
        for args in (("get", "x/../../y?z=1#", "1"), ("schema", "../whoami"), ("list", "a/b")):
            self.erp(*args)
        self.assertEqual(["/api/cli/v1/get/x%2F..%2F..%2Fy%3Fz%3D1%23/1", "/api/cli/v1/schema/..%2Fwhoami"],
                         [p for p, _ in self.a.seen[-3:-1]])
        self.assertTrue(self.a.seen[-1][0].startswith("/api/cli/v1/list/a%2Fb?"))

    def test_two_logins_at_one_moment_both_stay(self):
        runs = []
        for i in range(6):
            p = subprocess.Popen([sys.executable, ERP, "login", "--url", self.a.url, "--name", f"p{i}"], stdin=subprocess.PIPE,
                                 stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=self.env({}))
            p.stdin.write(b"tok-a\n")
            p.stdin.close()
            runs.append(p)
        self.assertEqual([0] * 6, [p.wait(30) for p in runs])
        self.assertEqual([f"p{i}" for i in range(6)], sorted(self.stored()["profiles"]))

    # ── where a token goes ───────────────────────────────────────────────

    def test_a_stored_token_is_not_sent_to_an_address_from_the_environment(self):
        self.ok("login", "--url", self.a.url, "--name", "a", stdin="tok-a\n")
        self.no("ERP_URL is set without ERP_TOKEN", "whoami", ERP_URL=self.b.url)
        self.no("ERP_TOKEN is set without ERP_URL", "whoami", ERP_TOKEN="tok-b")
        self.no("Which ERP is meant", "whoami", ERP_URL=self.b.url, ERP_TOKEN="tok-b", ERP_PROFILE="a")
        self.assertEqual([], self.b.seen)
        who = json.loads(self.ok("whoami", ERP_URL=self.b.url, ERP_TOKEN="tok-b").stdout)
        self.assertEqual(("bala", None, self.b.url), (who["username"], who["profile"], who["address"]))
        r = self.ok("--profile", "a", "whoami", ERP_URL=self.b.url, ERP_TOKEN="tok-b")
        self.assertIn("left aside", r.stderr)
        self.assertEqual({"tok-a"}, self.tokens_at(self.a))
        self.assertEqual({"tok-b"}, self.tokens_at(self.b))

    def test_a_redirect_is_not_followed(self):
        self.ok("login", "--url", self.a.url, "--name", "a", stdin="tok-a\n")
        for status in (301, 302, 303, 307, 308):
            self.a.instead = (status, {"Location": self.b.url + "/api/cli/v1/whoami"}, "")
            self.no("send us on to " + self.b.url, "whoami")
            self.no("send us on to", "create", "things", "--data", "{}", "--commit")
        self.assertEqual([], self.b.seen)

    @unittest.skipUnless(shutil.which("openssl"), "openssl makes the certificate")
    def test_over_https(self):
        cert, key = (os.path.join(self.dir.name, n) for n in ("cert.pem", "key.pem"))
        subprocess.run(["openssl", "req", "-x509", "-newkey", "rsa:2048", "-nodes", "-days", "2", "-subj", "/CN=127.0.0.1",
                        "-addext", "subjectAltName=IP:127.0.0.1", "-keyout", key, "-out", cert], check=True, capture_output=True)
        tls = ssl.SSLContext(ssl.PROTOCOL_TLS_SERVER)
        tls.load_cert_chain(cert, key)
        s = self.server({"tok-s": "sita"}, tls)

        self.no("CERTIFICATE_VERIFY_FAILED", "login", "--url", s.url, stdin="tok-s\n")
        self.no("CERTIFICATE_VERIFY_FAILED", "whoami", ERP_URL=s.url, ERP_TOKEN="tok-s")
        self.assertEqual([], s.seen)

        self.ok("login", "--url", s.url, "--name", "s", stdin="tok-s\n", SSL_CERT_FILE=cert)
        self.assertEqual("sita", self.user(SSL_CERT_FILE=cert))
        s.instead = (302, {"Location": self.b.url}, "")
        self.no("send us on to", "whoami", SSL_CERT_FILE=cert)
        self.assertEqual([], self.b.seen)

    def test_http_is_for_this_machine_only(self):
        for args, env in ((("login", "--url", "http://erp.example.test"), {}),
                          (("whoami",), {"ERP_URL": "http://erp.example.test", "ERP_TOKEN": "x"}),
                          (("login", "--url", "http://localhost.example.test"), {})):
            self.no("unencrypted", *args, **env)
        self.keep({"base": "http://erp.example.test", "token": "x"})
        self.no("unencrypted", "whoami")
        # Nor is a proxy told of it.
        self.assertEqual("asha", self.user(ERP_URL=self.a.url, ERP_TOKEN="tok-a", http_proxy=self.b.url))
        self.assertEqual([], self.b.seen)

    def test_an_address_that_hides_another(self):
        for url in ("https://erp.one.test@evil.test", "https://u:p@erp.one.test", "https://erp.one.test?x=1", "https://erp.one.test#x",
                    "https://erp.one.test\\@evil.test", "https://a b", "https://", "https://x:99999", "ftp://127.0.0.1"):
            r = self.erp("login", "--url", url, stdin="tok\n")
            self.assertEqual(1, r.returncode, url)
            self.assertNotIn("Traceback", r.stderr)
            self.assertNotIn("reach", r.stderr)

    # ── login ────────────────────────────────────────────────────────────

    def test_login_refuses_what_is_not_this_api_and_says_what_it_found(self):
        for instead, says in (
                ((200, {"Content-Type": "text/html"}, "<html><title>\n Login -  Shop\x1b[2J</title>"), 'a web page called "Login - Shop[2J"'),
                ((404, {"Content-Type": "application/json"}, {"message": "Not found"}), 'HTTP 404 and JSON saying "Not found"'),
                ((401, {"Content-Type": "application/json"}, {"error": "key"}), "HTTP 401 and JSON that is not this API's"),
                ((200, {"Content-Type": "application/json"}, [1]), "JSON that is not this API's"),
                ((302, {"Location": self.b.url}, ""), "sending us on to " + self.b.url),
                ((200, {"Content-Type": "image/png"}, "xyz"), "3 bytes of image/png")):
            self.a.instead = instead
            r = self.no(says, "login", "--url", self.a.url, stdin="tok-a\n")
            self.assertIn("No token was sent", r.stderr)
        self.assertEqual((set(), []), (self.tokens_at(self.a), self.b.seen))
        self.assertFalse(os.path.exists(self.path))

        self.a.shutdown()
        self.a.server_close()
        self.no("Could not reach", "login", "--url", self.a.url, stdin="tok-a\n")

    def test_login_saves_nothing_when_the_token_is_not_taken(self):
        self.no("did not take the token", "login", "--url", self.a.url, stdin="wrong\n")
        self.no("No token given", "login", "--url", self.a.url)
        self.no("not a token", "login", "--url", self.a.url, stdin="two words\n")
        self.a.instead, self.a.only_signed_in = (200, {}, {"success": True}), True
        self.no("did not say who", "login", "--url", self.a.url, stdin="tok-a\n")
        self.assertFalse(os.path.exists(self.path))

    def test_a_long_token_pasted_on_a_terminal_arrives_whole_and_is_not_shown(self):
        token = "k" * 1600
        self.a.tokens = {token: "asha"}
        for typed in (token + "\n", "\x1b[200~" + token + "\x1b[201~\r", "oops\x15x\x7f" + token + "\n"):
            code, shown = self.terminal("login", "--url", self.a.url, "--name", "a", typed=typed.encode())
            self.assertEqual(0, code, shown)
            self.assertNotIn("kkk", shown)
        self.assertEqual(token, self.stored()["profiles"]["a"]["token"])

    # ── a move ───────────────────────────────────────────────────────────

    def test_set_url_asks_for_the_token_again(self):
        self.ok("login", "--url", self.a.url, "--name", "shop", stdin="tok-a\n")
        before = self.stored()
        self.no("No token given", "set-url", self.b.url)
        self.no("did not take the token", "set-url", self.b.url, "--keep-token")     # it is another ERP after all
        self.assertEqual(before, self.stored())
        self.b.seen.clear()
        self.ok("set-url", self.b.url, stdin="tok-b\n")
        self.assertEqual({"tok-b"}, self.tokens_at(self.b))
        self.assertEqual({"shop": {"base": self.b.url, "token": "tok-b"}}, self.stored()["profiles"])
        self.assertEqual("bala", self.user())

    def test_set_url_takes_the_token_along_only_when_told(self):
        self.ok("login", "--url", self.a.url, stdin="tok-a\n")
        self.b.tokens = {"tok-a": "asha"}                               # the same ERP, moved
        r = self.ok("set-url", self.b.url, "--keep-token")
        # Called after its address, so it is called after the new one.
        name = f"127.0.0.1-{self.b.server_port}"
        self.assertIn(name, r.stdout)
        self.assertEqual((name, {name: {"base": self.b.url, "token": "tok-a"}}), (self.stored()["current"], self.stored()["profiles"]))

        self.a.instead = (200, {}, "<html>")
        self.no("does not answer as this API", "set-url", self.a.url, "--keep-token")
        self.assertEqual(self.b.url, self.stored()["profiles"][name]["base"])

    # ── before writing ───────────────────────────────────────────────────

    def test_a_terminal_is_told_where_a_commit_goes(self):
        self.both()
        says = re.escape(f"Writing to {self.a.url} (profile a)")
        self.assertRegex(self.terminal("create", "things", "--commit", "--profile", "a")[1], says)
        self.assertNotIn("Writing to", self.terminal("create", "things", "--profile", "a")[1])
        self.assertRegex(self.terminal("create", "things", "--commit", ERP_URL=self.b.url, ERP_TOKEN="tok-b")[1],
                         re.escape(f"Writing to {self.b.url} (from the environment)"))
        self.assertEqual("", self.ok("create", "things", "--commit").stderr)

    def test_no_address_is_written_into_the_command(self):
        with open(ERP) as fh:
            hosts = set(re.findall(r"https?://([A-Za-z0-9.-]+)", fh.read()))
        self.assertEqual({"erp.example.com"}, hosts)


if __name__ == "__main__":
    unittest.main()
