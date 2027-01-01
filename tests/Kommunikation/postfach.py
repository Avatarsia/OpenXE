"""HTTP und Chromium mit BrowserFixtures.php prepare und lokalem PostfachServer.php."""

import os
import re
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


MODULE = "index.php?module=kommunikation&action=list"
MAILBOX = MODULE + "&postfach=1"
DESKTOP = {"width": 1600, "height": 1000}
INBOX = {"direction": "in", "before": 0, "query": ""}
LABELS = {"archive": "OpenXE", "open": "OpenXE-Offen"}


def api(page, op, *, status=200, csrf=True, **fields):
    headers = {"X-CSRF-Token": page.locator("#kommunikation").get_attribute("data-token")} if csrf else {}
    response = page.request.post(MODULE, data={"op": op, **fields}, headers=headers, max_redirects=0)
    if response.status != status:
        raise AssertionError(f"{op}: HTTP {response.status}, erwartet {status}")
    body = response.json()
    if status != 200:
        if body.get("ok") is not False or not body.get("error") or "data" in body:
            raise AssertionError(f"{op}: Ablehnung ohne Nutzdaten erwartet")
        return
    if body.get("ok") is not True:
        raise AssertionError(f"{op}: Erfolg erwartet")
    return body["data"]


def message(row, direction="in"):
    return {"uid": row["uid"], "key": row["key"], "direction": direction}


def http_checks(page, reader):
    for session, employee in ((page, 710), (reader, 711)):
        session.goto(MODULE, wait_until="domcontentloaded")
        day = api(session, "day")
        if day["employee"] != employee or day["rights"]["mail"] != (employee == 710):
            raise AssertionError(f"Testsitzung oder Mailrecht fuer Mitarbeiter {employee} falsch")
    customer = api(page, "record", address=720)["customer"]
    if (customer["id"], customer["name"], customer["email"]) != (720, "Nora Test", "nora@example.org"):
        raise AssertionError("Testkundin fehlt, Abbruch vor dem Schreiben")

    first = api(page, "mailPage", **INBOX)
    last = api(page, "mailPage", **dict(INBOX, before=first["next"]))
    uids = [row["uid"] for row in first["rows"] + last["rows"]]
    if (first["mailbox"] != "office@example.org" or len(first["rows"]) != 25
            or uids != list(range(30, 0, -1)) or last["next"] != 0):
        raise AssertionError("Zwei Seiten mit genau 30 absteigenden Test-UIDs erwartet")
    rows = {row["uid"]: row for row in first["rows"]}
    if rows[28]["address"] != 720 or rows[28]["status"] != "customer" or rows[27]["status"] != "readonly":
        raise AssertionError("Kundenadresse oder CC-Nachricht falsch eingestuft")
    for uid in (30, 29):
        row = rows[uid]
        if (row["status"], row["peer"], row["address"], row["task"], row["label"]) != (
                "unknown", f"interessent{uid}@example.org", 0, "", ""):
            raise AssertionError(f"Frische unbekannte Testmail {uid} erwartet")

    selected = message(rows[30])
    label = dict(selected, label="archive")
    expect(reader.locator("#kommunikation .kz-tabs")).to_be_visible()
    expect(reader.locator("#kommunikation").get_by_role("link", name="Postfach")).to_have_count(0)
    if reader.request.get(MAILBOX, max_redirects=0).status != 403:
        raise AssertionError("Direktzugriff ohne Mailrecht muss HTTP 403 liefern")
    for op, fields in (("mailPage", INBOX), ("mailPreview", selected), ("mailLabel", label),
                       ("mailTake", message(rows[28]))):
        api(page, op, status=403, csrf=False, **fields)
        api(reader, op, status=422, **fields)
    for op, fields in (("mailPreview", selected), ("mailLabel", label)):
        api(page, op, status=422, **dict(fields, uid=0))
        api(page, op, status=422, **dict(fields, key=rows[29]["key"]))
    api(page, "mailLabel", status=422, **selected, label="invalid")
    api(page, "mailTake", status=422, **selected)
    api(page, "mailTake", status=422, **message(rows[28]), label="open")
    for uid in (28, 27):
        api(page, "mailLabel", status=422, **message(rows[uid]), label="archive")
    grant = api(page, "record", address=720)["allowed"]
    api(page, "consent", address=720, **dict(grant, mail=False))
    try:
        if any(row["uid"] == 28 for row in api(page, "mailPage", **INBOX)["rows"]):
            raise AssertionError("Mail nach Widerruf sichtbar")
        for op in ("mailPreview", "mailTake"):
            api(page, op, status=422, **message(rows[28]))
    finally:
        current = api(page, "record", address=720)["allowed"]
        api(page, "consent", address=720, **dict(current, mail=True))
    sent = api(page, "mailPage", direction="out", before=0, query="")["rows"]
    if [row["uid"] for row in sent] != [31] or sent[0]["peer"] != "interessent31@example.org":
        raise AssertionError("Gesendet muss genau Testmail 31 enthalten")
    api(page, "mailLabel", status=422, **message(sent[0], "out"), label="open")
    if any(re.search(r"interessent[0-9]+@example\.org", t["text"]) for t in api(page, "day")["tasks"]):
        raise AssertionError("Unmarkierte Testmail hat bereits eine Aufgabe erzeugt")
    print("PASS HTTP: Seitengrenzen, Mailrecht, CSRF, UID, Key, Label, Kunde, CC, Gesendet")


def layout(page, root, name, size):
    page.set_viewport_size(size)
    width = size["width"]
    if width < 735:
        page.wait_for_function(
            "document.querySelector('#kommunikation').getBoundingClientRect().width >= innerWidth - 32"
        )
    bounds = root.bounding_box()
    if not bounds or bounds["x"] < -1 or bounds["x"] + bounds["width"] > width + 1:
        raise AssertionError(f"Postfach bei {width}px ausserhalb des Viewports: {bounds}")
    if not root.evaluate("""node => [node, ...node.querySelectorAll('.kz-toolbar, .kz-list, .kz-panel, .kz-work')]
            .every(el => el.scrollWidth <= el.clientWidth + 1)"""):
        raise AssertionError(f"Horizontaler Overflow im Postfach bei {width}px")
    if os.getenv("KZ_SHOTS"):
        folder = Path(os.environ["KZ_SHOTS"])
        folder.mkdir(parents=True, exist_ok=True)
        page.screenshot(path=folder / f"postfach-{name}.png", full_page=True)


def exercise(desk, base):
    link = desk.locator("#kommunikation").get_by_role("link", name="Postfach", exact=True)
    expect(link).to_have_attribute("href", MAILBOX)
    with desk.context.expect_page() as opened:
        link.click()
    page = opened.value
    expect(page).to_have_url(base + MAILBOX)
    root = page.locator("#kommunikation")
    items = root.locator("button[data-uid]")
    labels = root.locator("[data-label]")
    task = root.locator('[data-action="task"]')
    search = root.locator('input[type="search"]')
    more = root.locator('[data-action="next"]')
    prev = root.locator('[data-action="prev"]')

    def item(uid):
        return root.locator(f'button[data-uid="{uid}"]')

    def select(uid):
        expect(item(uid)).to_contain_text(f"Anfrage {uid}")
        item(uid).click()
        expect(root.locator(".kp-preview")).to_have_text(f"Nachricht {uid}")

    def save(uid, label, direction="in"):
        button = root.locator(f'[data-label="{label}"]')
        expect(button).to_have_text(LABELS[label])
        with page.expect_response(
            lambda r: r.url == base + MODULE and r.request.method == "POST"
            and r.request.post_data_json.get("op") == "mailLabel"
        ) as result:
            button.click()
        response = result.value
        payload = response.request.post_data_json
        if not response.ok or (payload["direction"], payload["uid"], payload["label"]) != (direction, uid, label):
            raise AssertionError(f"Falscher Label-Request fuer UID {uid}, HTTP {response.status}")
        updated = response.json()["data"]
        if (updated["uid"], updated["label"], updated["status"]) != (uid, label, "assign") or not re.fullmatch(
                r"mail:[1-9][0-9]*", updated["task"]):
            raise AssertionError(f"Zuordnung fuer UID {uid} fehlt")
        expect(labels).to_have_count(0)
        expect(root.locator(".kp-links b")).to_have_text(LABELS[label])
        expect(task).to_have_text("Zur Zuordnung")
        expect(task).to_have_attribute("href", MODULE + "&mail=" + updated["task"].split(":")[1])
        retry = api(page, **payload)
        if (retry["task"], retry["label"]) != (updated["task"], label):
            raise AssertionError(f"Wiederholung hat Zuordnung oder Label fuer UID {uid} geaendert")
        if direction == "in":
            opposite = "open" if label == "archive" else "archive"
            api(page, status=422, **dict(payload, label=opposite))
        tasks = [t for t in api(page, "day")["tasks"] if f"interessent{uid}@example.org" in t["text"]]
        if [(t["id"], t["type"], t["archive"]) for t in tasks] != [(updated["task"], "assign", label == "archive")]:
            raise AssertionError(f"Genau eine passende Zuordnung fuer UID {uid} erwartet")
        signature = tasks[0].get("candidate", {}).get("signature")
        if uid == 29 and tasks[0].get("candidate"):
            assert signature == {"strasse": "Musterweg 17", "plz": "01234", "ort": "Musterstadt",
                                 "land": "DE", "telefon": "+49 30 23125 001", "mobil": "0152 28817386"}
        else:
            assert not signature

    expect(items).to_have_count(25)
    expect(root.locator('[data-direction="in"]')).to_have_text("Eingang")
    expect(root.locator('[data-direction="out"]')).to_have_text("Gesendet")
    expect(search).to_have_attribute("placeholder", "Adresse oder Betreff")
    expect(root.locator('[data-action="search"]')).to_have_text("Suchen")
    expect(root.locator('[data-action="refresh"]')).to_have_text("Aktualisieren")
    expect(more).to_have_text("Weiter")
    expect(prev).to_have_text("Zur\u00fcck")
    expect(prev).to_be_disabled()
    more.click()
    expect(items).to_have_count(5)
    expect(item(1)).to_be_visible()
    expect(more).to_be_disabled()
    prev.click()
    expect(items).to_have_count(25)
    search.fill("Anfrage 5")
    root.locator('[data-action="search"]').click()
    expect(items).to_have_count(1)
    expect(item(5)).to_contain_text("interessent5@example.org")
    search.fill("nora@example.org")
    search.press("Enter")
    expect(item(28)).to_be_visible()
    expect(items).to_have_count(1)
    search.fill("")
    root.locator('[data-action="refresh"]').click()
    expect(items).to_have_count(25)
    select(26)
    expect(root.locator("img, [onerror]")).to_have_count(0)
    item(27).click()
    expect(root.locator(".kz-work")).to_contain_text("Nur Anzeige")
    expect(labels).to_have_count(0)
    select(28)
    expect(item(28)).to_contain_text("nora@example.org")
    expect(labels).to_have_count(0)
    address = root.locator('[data-action="address"]')
    expect(address).to_have_text("Zur Kundenakte")
    expect(address).to_have_attribute("href", MODULE + "&address=720")
    take = root.locator('[data-action="import"]')
    expect(take).to_have_text("Jetzt \u00fcbernehmen")
    with page.expect_response(lambda r: r.url == base + MODULE and r.request.method == "POST"
                              and r.request.post_data_json.get("op") == "mailTake") as result:
        take.click()
    taken = result.value.json()["data"]
    if taken["status"] != "open" or taken["address"] != 720 or taken["label"]:
        raise AssertionError("Direkte Kundenmail muss ohne Label in die Akte")
    if api(page, "mailTake", **message(taken)) != taken:
        raise AssertionError("Wiederholte Einzeluebernahme muss stabil bleiben")
    expect(take).to_have_count(0)
    address.click()
    expect(root.locator(".kz-profile")).to_contain_text("K-720")
    page.goto(MAILBOX, wait_until="domcontentloaded")
    print("PASS Browser: Navigation, Suche, HTML-Betreff, CC, automatische Kundenakte")

    select(30)
    expect(item(30)).to_contain_text("interessent30@example.org")
    expect(labels).to_have_count(2)
    layout(page, root, "desktop", DESKTOP)
    layout(page, root, "mobil", {"width": 390, "height": 844})
    page.set_viewport_size(DESKTOP)
    save(30, "archive")
    task.click()
    work = root.locator(".kz-work")
    expect(work.locator("h2")).to_have_text("E-Mail zuordnen")
    expect(work).to_contain_text("interessent30@example.org")
    expect(work).to_contain_text("nur im Verlauf")
    page.goto(MAILBOX, wait_until="domcontentloaded")
    select(30)
    expect(labels).to_have_count(0)
    expect(root.locator(".kp-links b")).to_have_text("OpenXE")
    expect(task).to_be_visible()
    select(29)
    save(29, "open")
    root.locator('[data-direction="out"]').click()
    select(31)
    expect(item(31)).to_contain_text("interessent31@example.org")
    expect(labels).to_have_count(1)
    save(31, "archive", "out")
    root.locator('[data-direction="in"]').click()
    select(29)
    expect(root.locator(".kp-links b")).to_have_text("OpenXE-Offen")
    expect(labels).to_have_count(0)
    print("PASS Browser: beide Labels, Zuordnungslink, Wiederholung ohne Duplikate, Desktop und Mobil")


def main():
    base = os.environ["KZ_TEST_URL"].rstrip("/") + "/"
    if not re.fullmatch(r"http://(?:127\.0\.0\.1|localhost)(?::[0-9]+)?/www/", base):
        raise ValueError("KZ_TEST_URL muss eine lokale HTTP-URL unter /www/ sein")
    errors = []

    def console(message):
        location = message.location.get("url", "")
        if message.type != "error" or (
                message.text.startswith("Failed to load resource") and "kommunikation" not in location):
            return
        errors.append(f"Konsole {urlsplit(location).path}: {message.text[:300]}")

    def unexpected_dialog(dialog):
        errors.append("Unerwarteter Dialog")
        dialog.dismiss()

    def monitor(page):
        page.on("pageerror", lambda error: errors.append(error.message[:300]))
        page.on("console", console)
        page.on("dialog", unexpected_dialog)

    def session(browser, key):
        context = browser.new_context(base_url=base, viewport=DESKTOP, service_workers="block")
        context.set_default_timeout(10000)
        context.on("page", monitor)
        context.route("**/*", lambda route: route.continue_()
                      if urlsplit(route.request.url).netloc == urlsplit(base).netloc else route.abort())
        context.add_cookies([{"name": "PHPSESSID", "value": os.environ[key], "url": base}])
        return context.new_page()

    with sync_playwright() as playwright:
        expect.set_options(timeout=10000)
        browser = playwright.chromium.launch()
        try:
            page = session(browser, "KZ_TEST_SESSION")
            reader = session(browser, "KZ_TEST_READER")
            http_checks(page, reader)
            reader.context.close()
            exercise(page, base)
            page.context.close()
        finally:
            browser.close()
    if errors:
        raise AssertionError("Browserfehler:\n" + "\n".join(dict.fromkeys(errors)))


if __name__ == "__main__":
    main()
