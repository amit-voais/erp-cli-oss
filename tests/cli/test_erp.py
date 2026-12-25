"""bin/erp against a stand-in server on this machine.   python3 tests/cli/test_erp.py"""

import csv
import http.server
import json
import os
import subprocess
import sys
import tempfile
import threading
import unittest
import urllib.parse

ERP = os.path.join(os.path.dirname(__file__), "..", "..", "bin", "erp")


class Server(http.server.BaseHTTPRequestHandler):
    """Remembers what was asked, and answers from a list or from a made-up shop."""
    asked, answers, saved = [], [], {}

    def log_message(self, *a):
        pass

    def do_GET(self):
        self.reply(None)

    def do_POST(self):
        self.reply(dict(urllib.parse.parse_qsl(self.rfile.read(int(self.headers["Content-Length"])).decode())))

    def reply(self, form):
        path = self.path.split("/api/cli/v1/")[1]
        Server.asked.append((path, form))
        status, body, headers = Server.answers.pop(0) if Server.answers else (200, self.shop(path, form), {})
        if status == "drop":  # the write happened, the answer was lost
            self.shop(path, form)
            self.connection.close()
            return
        if isinstance(body, tuple):
            status, body = body
        raw = body if isinstance(body, bytes) else json.dumps(body).encode()
        self.send_response(status)
        for k, v in headers.items():
            self.send_header(k, v)
        self.send_header("Content-Length", str(len(raw)))
        self.end_headers()
        self.wfile.write(raw)

    def shop(self, path, form):
        if path.startswith("whoami"):
            return {"success": True, "username": "u", "business": "B", "business_id": 7}
        if path.startswith("actions"):
            return {"success": True, "actions": [{"resource": "things", "action": "create", "label": "Make", "input": {
                "name": {"type": "string", "required": True}, "lines": {"type": "list", "fields": {}}, "payment": {"type": "object", "fields": {}}}},
                {"resource": "things", "action": "update", "label": "Change", "input": {"id": {"type": "record"}, "price": {"type": "number"}}}]}
        if path.startswith("report/"):
            return {"success": True, "data": {"rows": [{"a": 1, "b": "=1+1"}, {"a": 2, "c": [1]}], "two": [{"x": 1}]}}
        if path.startswith("write/"):
            data = json.loads(form["data"])
            if data.get("name") == "bad":
                return 422, {"success": False, "message": "name is bad"}
            key = form.get("idempotency_key")
            answer = {"success": True, "committed": form["commit"] == "1", "result": {"id": len(Server.saved) + 1}}
            if form["commit"] == "1" and key in Server.saved:
                answer["repeated"] = True
            elif form["commit"] == "1":
                Server.saved[key] = data
            return answer
        return {"success": True, "rows": []}


class ErpTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.server = http.server.ThreadingHTTPServer(("127.0.0.1", 0), Server)
        threading.Thread(target=cls.server.serve_forever, daemon=True).start()

    @classmethod
    def tearDownClass(cls):
        cls.server.shutdown()
        cls.server.server_close()

    def setUp(self):
        Server.asked, Server.answers, Server.saved = [], [], {}
        self.dir = tempfile.TemporaryDirectory()
        self.addCleanup(self.dir.cleanup)

    def erp(self, *args, stdin="", at="127.0.0.1"):
        env = {**os.environ, "HOME": self.dir.name, "ERP_TOKEN": "t", "ERP_URL": f"http://{at}:{self.server.server_port}"}
        return subprocess.run([sys.executable, ERP, *args], input=stdin, capture_output=True, text=True, env=env, cwd=self.dir.name, timeout=60)

    def write(self, name, text):
        with open(os.path.join(self.dir.name, name), "w") as fh:
            fh.write(text)
        return name

    def results(self, name):
        with open(os.path.join(self.dir.name, name), newline="") as fh:
            return [(r["row"], r["status"]) for r in csv.DictReader(fh)]

    def forms(self):
        return [f for p, f in Server.asked if f is not None]

    def test_do_and_its_shortcuts(self):
        self.assertEqual(0, self.erp("do", "things", "approve", "--id", "5", "--data", '{"a": 1}').returncode)
        self.assertEqual(0, self.erp("delete", "things", "--id", "5", "--commit", "--key", "k").returncode)
        self.assertEqual(0, self.erp("create", "things", "--data", "-", stdin='{"name": "x"}').returncode)
        self.assertEqual(["write/things/approve", "write/things/delete", "write/things/create"], [p for p, _ in Server.asked])
        self.assertEqual({"data": '{"a": 1, "id": 5}', "commit": "0"}, self.forms()[0])
        self.assertEqual({"data": '{"id": 5}', "commit": "1", "idempotency_key": "k"}, self.forms()[1])
        self.assertEqual({"name": "x"}, json.loads(self.forms()[2]["data"]))

    def test_a_file_can_go_along(self):
        self.write("a.txt", "hello")
        self.write("d.json", '{"name": "x"}')
        self.assertEqual(0, self.erp("do", "things", "create", "--file", "d.json", "--attach", "doc=a.txt").returncode)
        self.assertEqual({"name": "x", "doc": {"name": "a.txt", "content_base64": "aGVsbG8="}}, json.loads(self.forms()[0]["data"]))

    def test_every_failure_has_a_non_zero_exit(self):
        Server.answers = [(403, {"success": False, "message": "your role does not"}, {}), (200, b"<html>", {}), (500, b"<html>", {}), (401, {"message": "Unauthenticated."}, {})]
        for says in ("your role does not", "web page", "web page", "Token rejected"):
            r = self.erp("list", "things")
            self.assertEqual((1, True), (r.returncode, says in r.stderr), r.stderr)
        self.assertEqual(1, self.erp("create", "things", "--data", "{").returncode)
        self.assertEqual(1, self.erp("create", "things", "--data", "[]").returncode)

    def test_a_lost_answer_names_the_key_to_ask_again_with(self):
        Server.answers = [("drop", None, {})]
        r = self.erp("create", "things", "--data", '{"name": "x"}', "--commit")
        self.assertEqual(1, r.returncode)
        self.assertIn("--key " + self.forms()[0]["idempotency_key"], r.stderr)

    def test_any_answer_that_is_not_the_apis_own_names_the_key_too(self):
        for status, body in ((504, b"<html>Gateway Timeout"), (502, b""), (200, b"<html>"), (500, {"success": False, "message": "It broke"})):
            Server.asked, Server.answers = [], [(status, body, {})]
            r = self.erp("create", "things", "--data", '{"name": "x"}', "--commit")
            self.assertEqual(1, r.returncode)
            self.assertIn("--key " + self.forms()[0]["idempotency_key"], r.stderr)
            self.assertIn("may or may not", r.stderr)
        # A plain no is a no, and a preview saved nothing whatever was said.
        Server.answers = [(422, {"success": False, "message": "name is bad"}, {}), (502, b"<html>", {})]
        self.assertNotIn("may or may not", self.erp("create", "things", "--data", '{"name": "x"}', "--commit").stderr)
        self.assertNotIn("may or may not", self.erp("create", "things", "--data", '{"name": "x"}').stderr)

    def test_bulk_asks_again_after_a_gateway_gave_up_and_says_when_it_cannot_tell(self):
        self.write("r.csv", "name\nA\nB\n")
        ok = lambda p, f=None: (200, Server.shop(Server, p, f), {})
        Server.answers = [ok("actions"), ok("whoami"), (504, b"<html>", {}), ("drop", None, {})]
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "r.csv", "--commit").returncode)
        self.assertEqual(["A", "B"], [v["name"] for v in Server.saved.values()])
        self.assertEqual([("2", "done"), ("3", "done")], self.results("r.things-create.result.csv"))

        self.write("q.csv", "name\nC\n")
        Server.answers = [ok("actions"), ok("whoami"), (500, {"success": False, "message": "It broke"}, {})]
        r = self.erp("bulk", "things", "create", "--file", "q.csv", "--commit")
        self.assertEqual((1, [("2", "unsure")]), (r.returncode, self.results("q.things-create.result.csv")))
        key = self.forms()[-1]["idempotency_key"]
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "q.csv", "--commit").returncode)
        self.assertEqual(key, self.forms()[-1]["idempotency_key"])

    def test_bulk_says_when_a_row_was_done_by_another_file(self):
        for day in ("monday", "tuesday"):
            self.write(day + ".csv", "name\nRamesh\n")
            r = self.erp("bulk", "things", "create", "--file", day + ".csv", "--commit")
        self.assertEqual(1, len(Server.saved))
        self.assertEqual((0, 1), (json.loads(r.stdout)["done"], json.loads(r.stdout)["repeated"]))
        self.assertEqual([("2", "repeated")], self.results("tuesday.things-create.result.csv"))
        self.assertIn("NOT done", r.stderr)
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "tuesday.csv", "--commit", "--key", "tuesday").returncode)
        self.assertEqual(2, len(Server.saved))

    def test_bulk_on_another_server_starts_afresh(self):
        self.write("r.csv", "name\nA\n")
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "r.csv", "--commit").returncode)
        r = self.erp("bulk", "things", "create", "--file", "r.csv", "--commit", at="localhost")
        self.assertEqual((0, 1), (r.returncode, json.loads(r.stdout)["done"]))
        self.assertIn("127.0.0.1", r.stderr)
        self.assertEqual(2, len({f["idempotency_key"] for f in self.forms()}))
        with open(os.path.join(self.dir.name, "r.things-create.result.csv"), newline="") as fh:
            self.assertEqual(["127.0.0.1", "localhost"], [r["server"].split("/")[2].split(":")[0] for r in csv.DictReader(fh)])

    def test_a_price_put_back_is_sent(self):
        prices = lambda: [v["price"] for v in Server.saved.values() if v["id"] == "1"]
        run = lambda f: self.assertEqual(0, self.erp("bulk", "things", "update", "--file", f, "--commit").returncode)
        for price in ("100", "120", "100"):      # the same file, edited
            self.write("p.csv", f"id,price\n1,{price}\n2,5\n")
            run("p.csv")
        self.assertEqual(["100", "120", "100"], prices())
        sent = len(self.forms())
        run("p.csv")                              # and run again with nothing changed
        self.assertEqual(sent, len(self.forms()))

        Server.saved = {}
        for name, price in (("a", "100"), ("b", "120"), ("c", "100")):      # three files
            self.write(name + ".csv", f"id,price\n1,{price}\n")
            run(name + ".csv")
        self.assertEqual(["100", "120", "100"], prices())

        Server.saved = {}
        self.write("d.csv", "id,price\n1,1\n1,2\n1,1\n")                # one file, and it was stopped after two
        run("d.csv")
        self.assertEqual(["1", "2", "1"], prices())
        path = os.path.join(self.dir.name, "d.things-update.result.csv")
        with open(path) as fh:
            lines = fh.readlines()
        with open(path, "w") as fh:
            fh.writelines(lines[:3])
        sent = len(self.forms())
        run("d.csv")
        self.assertEqual({"id": "1", "price": "1"}, json.loads(self.forms()[sent]["data"]))

    def test_bulk_reads_a_csv_and_keeps_a_record(self):
        self.write("r.csv", "name,payment.amount,items.0.q,items.1.q,lines\nA,5,1,2,\nbad,,,,\n\"C, D\",,,,\"[{\"\"q\"\": 1}]\"\n")
        r = self.erp("bulk", "things", "create", "--file", "r.csv")
        self.assertEqual(1, r.returncode)
        self.assertEqual([("2", "checked"), ("3", "failed")], self.results("r.things-create.preview.csv"))
        self.assertEqual({}, Server.saved)

        r = self.erp("bulk", "things", "create", "--file", "r.csv", "--commit", "--continue")
        self.assertEqual(1, r.returncode)
        self.assertEqual([("2", "done"), ("3", "failed"), ("4", "done")], self.results("r.things-create.result.csv"))
        self.assertEqual([{"name": "A", "payment": {"amount": "5"}, "items": [{"q": "1"}, {"q": "2"}]}, {"name": "C, D", "lines": [{"q": 1}]}], list(Server.saved.values()))

    def test_bulk_again_never_doubles(self):
        self.write("r.csv", "name\nA\nA\nB\n")
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "r.csv", "--commit").returncode)
        self.assertEqual(["A", "A", "B"], [v["name"] for v in Server.saved.values()])
        sent = len(self.forms())

        r = self.erp("bulk", "things", "create", "--file", "r.csv", "--commit")
        self.assertEqual((0, 3), (r.returncode, json.loads(r.stdout)["skipped"]))
        self.assertEqual(sent, len(self.forms()))

        # Without the record, and with the rows in another order, the keys still hold.
        os.remove(os.path.join(self.dir.name, "r.things-create.result.csv"))
        self.write("r.csv", "name\nB\nA\nA\n")
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "r.csv", "--commit").returncode)
        self.assertEqual(3, len(Server.saved))

        # Doing it again on purpose.
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "r.csv", "--commit", "--key", "january").returncode)
        self.assertEqual(6, len(Server.saved))

    def test_bulk_waits_when_told_and_asks_again_when_the_line_drops(self):
        self.write("r.json", '[{"name": "A"}]')
        ok = lambda p, f=None: (200, Server.shop(Server, p, f), {})
        Server.answers = [ok("actions"), ok("whoami"), (429, {"message": "Too Many Attempts."}, {"Retry-After": "1"}), ("drop", None, {}),
                          (409, {"success": False, "message": "still being worked on"}, {})]
        self.assertEqual(0, self.erp("bulk", "things", "create", "--file", "r.json", "--commit").returncode)
        self.assertEqual(1, len(Server.saved))
        self.assertEqual(1, len({f["idempotency_key"] for f in self.forms()}))
        self.assertEqual(4, len(self.forms()))

    def test_bulk_refuses_a_file_it_could_misread(self):
        for text in ("name,name\nA,B\n", "name,\nA,B\n", "name,b\nA\n", "name\nA,B\n", "payment.amount,payment\n1,{}\n"):
            self.write("r.csv", text)
            self.assertEqual(1, self.erp("bulk", "things", "create", "--file", "r.csv", "--commit").returncode, text)
        self.assertEqual(1, self.erp("bulk", "things", "explode", "--file", "r.csv").returncode)
        self.assertEqual({}, Server.saved)

    def test_reports(self):
        self.assertEqual(0, self.erp("report", "pl", "--param", "from=2026-01-01", "--csv", "o.csv").returncode)
        self.assertEqual("report/pl?from=2026-01-01", Server.asked[0][0])
        with open(os.path.join(self.dir.name, "o.csv"), encoding="utf-8-sig", newline="") as fh:
            self.assertEqual([["a", "b", "c"], ["1", "'=1+1", ""], ["2", "", "[1]"]], list(csv.reader(fh)))
        self.assertEqual(0, self.erp("report", "pl", "--csv", "o.csv", "--table", "two").returncode)
        self.assertEqual(0, self.erp("gst", "sales", "--from", "2026-12-01", "--to", "2026-12-31", "--register").returncode)
        self.assertEqual("report/gst_sales?from=2026-12-01&to=2026-12-31&register=1", Server.asked[-1][0])


if __name__ == "__main__":
    unittest.main()
