"""HTTP integration checks for the disposable OpenXE communication fixtures.

Run with python tests/Kommunikation/http_checks.py after BrowserFixtures.php
prepare. KZ_TEST_SESSION and KZ_TEST_READER are PHPSESSIDs
for 710 and 711. KZ_DEVICE and KZ_SECRET come from provision 710. KZ_CERT is
the PEM test CA for the HTTPS server with IP subjectAltName 127.0.0.1.
"""

import hmac
import json
import os
import re
import secrets
import ssl
import time
import unittest
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta
from html.parser import HTMLParser
from http.client import HTTPException
from threading import Barrier
from urllib.error import HTTPError, URLError
from urllib.request import HTTPRedirectHandler, HTTPSHandler, ProxyHandler, Request, build_opener


HTTP = "http://127.0.0.1:19834/www/"
HTTPS = "https://127.0.0.1:19835/www/"
DESK = "index.php?module=kommunikation&action="
PHONE = "+493023125000"
TIMEOUT = 15


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, *args):
        return None


def request(path, headers, body=None, tls=None):
    # No system proxy, redirects, session cookie jar or shared connection.
    opener = build_opener(ProxyHandler({}), NoRedirect(), HTTPSHandler(context=tls))
    url = (HTTPS if tls else HTTP) + path
    if body is not None:
        headers = {**headers, "Content-Type": "application/json"}
    try:
        try:
            response = opener.open(Request(url, body, headers), timeout=TIMEOUT)
        except HTTPError as error:
            response = error
        with response:
            return response.status, response.read()
    except (OSError, HTTPException, ValueError) as error:
        reason = error.reason if isinstance(error, URLError) else error
        raise AssertionError(f"{url} failed ({type(reason).__name__}, timeout {TIMEOUT}s)") from None


class Module(HTMLParser):
    token = None

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == "div" and attrs.get("id") == "kommunikation":
            self.token = attrs.get("data-token")


def session(variable):
    headers = {"Cookie": "PHPSESSID=" + os.environ[variable]}
    status, page = request(DESK + "list", headers)
    module = Module()
    module.feed(page.decode("utf-8"))
    if status != 200 or not module.token:
        raise AssertionError(f"{variable}: missing module or CSRF token (HTTP {status})")
    return {**headers, "X-CSRF-Token": module.token}


def encode(data):
    return json.dumps(data, separators=(",", ":")).encode()


def api(headers, op, *, expect=200, **fields):
    action = "phone" if op == "poll" else "list"
    status, body = request(DESK + action, headers, encode({"op": op, **fields}))
    if status != expect:
        raise AssertionError(f"{op}: expected HTTP {expect}, got {status}")
    # OpenXE refuses the phone action before the module runs.
    if status == 401 and b"permission-box" in body:
        return
    try:
        result = json.loads(body)
    except ValueError:
        raise AssertionError(f"{op}: expected JSON (HTTP {status})") from None
    if expect != 200:
        if result.get("ok") is not False or not result.get("error") or "data" in result:
            raise AssertionError(f"{op}: expected refusal without data (HTTP {status})")
        return
    if result.get("ok") is not True:
        raise AssertionError(f"{op}: expected success (HTTP {status})")
    return result["data"]


def signed_call(device, key, number):
    event = secrets.token_hex(16)
    caller = hmac.digest(key, f"caller\n{event}\n{number}".encode(), "sha256").hex()
    body = encode({"event": event, "at": int(time.time()), "caller": caller})
    signature = hmac.digest(key, f"openxe-call-v1\n{device}\n".encode() + body, "sha256").hex()
    return {"X-Call-Device": device, "X-Call-Signature": signature}, body


class CommunicationHTTP(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        cls.device = os.environ["KZ_DEVICE"]
        secret = os.environ["KZ_SECRET"]
        if not re.fullmatch("[a-f0-9]{32}", cls.device) or not re.fullmatch("[a-f0-9]{64}", secret):
            raise ValueError("Check KZ_DEVICE and KZ_SECRET from provision 710")
        cls.key = bytes.fromhex(secret)
        cls.tls = ssl.create_default_context(cafile=os.environ["KZ_CERT"])
        cls.writer = session("KZ_TEST_SESSION")
        cls.reader = session("KZ_TEST_READER")
        if api(cls.writer, "day")["employee"] != 710 or api(cls.reader, "day")["employee"] != 711:
            raise AssertionError("Expected fixture employees 710 and 711")
        record = api(cls.writer, "record", address=720)
        customer = record["customer"]
        if (customer["id"], customer["name"], customer["phone"]) != (720, "Nora Test", PHONE):
            raise AssertionError("Missing Nora Test fixture, refusing writes")
        if not all(record["allowed"][channel] for channel in ("phone", "mail", "wa")):
            raise AssertionError("Nora Test needs all three consents")

    def test_session_and_csrf(self):
        token = {"X-CSRF-Token": self.writer["X-CSRF-Token"]}
        status, body = request(DESK + "list", token, encode({"op": "record", "address": 720}))
        self.assertTrue(status in (401, 403) or (status == 200 and b'login-container' in body),
                        f"Expected login without a session (HTTP {status})")
        self.assertFalse(any(value in body for value in (b"Nora Test", b"K-720", b"nora@example.org")))
        cookie = {"Cookie": self.writer["Cookie"]}
        api(cookie, "record", expect=403, address=720)
        api({**self.reader, **cookie}, "record", expect=403, address=720)
        api(cookie, "save", expect=403, address=720, channel="note", key=secrets.token_hex(16), text="No CSRF")

    def test_address_and_job_scope(self):
        self.assertEqual([item["id"] for item in api(self.writer, "search", query="AN-071")], [720])
        for query in ("K-722", "AN-073"):
            self.assertFalse(api(self.writer, "search", query=query))
        status, _ = request(DESK + "list&address=722", self.writer)
        self.assertEqual(status, 403)
        api(self.writer, "record", address=722, expect=422)
        record = api(self.writer, "record", address=720)
        jobs = {job["id"] for job in record["jobs"]}
        self.assertIn("angebot:730", jobs)
        self.assertFalse((jobs | {event["job"] for event in record["history"]}) & {"angebot:731", "angebot:732"})
        for address, job in ((722, ""), (720, "angebot:731"), (720, "angebot:732")):
            with self.subTest(address=address, job=job):
                api(self.writer, "save", expect=422, address=address, job=job,
                    channel="note", key=secrets.token_hex(16), text="Scope test")

    def test_reader(self):
        day = api(self.reader, "day")
        self.assertFalse(any(day["rights"].values()))
        record = api(self.reader, "record", address=720)
        self.assertEqual(record["customer"]["id"], 720)
        self.assertFalse(record["jobs"])
        self.assertFalse(api(self.reader, "search", query="AN-071"))
        api(self.reader, "save", expect=422, address=720, channel="note",
            key=secrets.token_hex(16), text="Read-only test")
        api(self.reader, "consent", expect=422, address=720, **record["allowed"])

    def test_parallel_note_and_reminder(self):
        now = datetime.fromisoformat(api(self.writer, "day")["now"])
        # Only reminders due today or earlier are listed. Avoid a midnight race.
        due = now.replace(hour=23, minute=59, second=0)
        if due - now < timedelta(minutes=1):
            due += timedelta(days=1)
        text = "HTTP note " + secrets.token_hex(8)
        draft = dict(address=720, job="angebot:730", channel="note", text=text, call=0,
                     key=secrets.token_hex(16), due=due.strftime("%Y-%m-%d %H:%M"), owner=710)
        ready = Barrier(2, timeout=TIMEOUT)

        def save():
            ready.wait()
            return api(self.writer, "save", **draft)

        with ThreadPoolExecutor(max_workers=2) as pool:
            futures = [pool.submit(save) for _ in range(2)]
            first, second = [future.result() for future in futures]
        self.assertTrue(first == second and first["note"] > 0 and first["due"] > 0,
                        "Parallel saves must return the same note and reminder IDs")
        history = api(self.writer, "record", address=720)["history"]
        self.assertEqual([(e["channel"], e["job"]) for e in history if e["text"] == text],
                         [("note", draft["job"])])
        self.assertFalse(any(e["text"] == text for e in api(self.reader, "record", address=720)["history"]))
        day = api(self.writer, "day")
        if due.date() <= datetime.fromisoformat(day["now"]).date():
            tasks = [t for t in day["tasks"] if t["text"] == text]
            self.assertEqual([t["id"] for t in tasks], [f"due:{first['due']}"])
            self.assertEqual((tasks[0]["address"], tasks[0]["job"], tasks[0]["at"]),
                             (720, draft["job"], due.isoformat(" ")))
        finish = dict(address=720, id=first["due"], expected=due.isoformat(" "), text="HTTP done")
        api(self.reader, "complete", expect=422, **finish)
        api(self.writer, "complete", **finish)
        api(self.writer, "complete", expect=422, **finish)

    def test_signed_call(self):
        def deliver(message, expect=204, tls=self.tls):
            status, body = request("kommunikation_call/index.php", *message, tls=tls)
            self.assertEqual(status, expect)
            self.assertEqual(len(body), 0, "Call receiver must not return customer information")

        def calls(user):
            return [t for t in api(user, "day")["tasks"] if t["type"] == "call"]

        existing = {t["id"] for t in calls(self.writer)}

        def new_cards(cards):
            return [t for t in cards if t["id"] not in existing]

        headers, body = signed_call(self.device, self.key, PHONE)
        deliver((headers, body), 403, tls=None)
        deliver(({**headers, "X-Call-Signature": "0" * 64}, body), 403)
        deliver(signed_call(self.device, self.key, "+493023125099"))
        self.assertFalse(new_cards(calls(self.writer)))
        self.assertFalse(new_cards(api(self.writer, "poll")))
        deliver((headers, body))
        deliver((headers, body))
        cards = new_cards(api(self.writer, "poll"))
        self.assertEqual(len(cards), 1)
        card = cards[0]
        self.assertRegex(card["id"], r"^call:[1-9][0-9]*$")
        self.assertEqual((card["type"], card["address"], card["name"]), ("call", 720, "Nora Test"))
        self.assertEqual([t["id"] for t in new_cards(calls(self.writer))], [card["id"]])
        self.assertFalse(calls(self.reader))
        api(self.reader, "poll", expect=401)
        call = int(card["id"].split(":")[1])
        api(self.reader, "dismiss", expect=422, id=call, address=720)
        api(self.writer, "dismiss", expect=422, id=call, address=721)
        api(self.writer, "dismiss", id=call, address=720)
        self.assertFalse(new_cards(api(self.writer, "poll")))
        deliver((headers, body))
        self.assertFalse(new_cards(calls(self.writer)), "Retry reopened the dismissed card")


if __name__ == "__main__":
    unittest.main(verbosity=2)
