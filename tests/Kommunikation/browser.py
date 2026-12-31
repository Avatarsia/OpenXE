"""Local OpenXE integration test. Writes only to the disposable Nora Test fixture."""

import os
import re
from datetime import date, timedelta
from pathlib import Path
from urllib.parse import urlsplit
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright


def layout(page, root, name, width, height):
    page.set_viewport_size({"width": width, "height": height})
    expect(root.locator(".kz-work textarea")).to_be_visible()
    if width < 735:
        page.wait_for_function(
            "document.querySelector('#kommunikation').getBoundingClientRect().width >= innerWidth - 32"
        )
    bounds = root.bounding_box()
    if not bounds or bounds["x"] < -1 or bounds["x"] + bounds["width"] > width + 1:
        raise AssertionError(f"{name} outside viewport: {bounds}")
    if not root.evaluate("(node) => node.scrollWidth <= node.clientWidth + 1"):
        raise AssertionError(f"Horizontal overflow in module at {width}px")
    columns = root.locator(".kz-body").evaluate(
        "(node) => getComputedStyle(node).gridTemplateColumns.split(' ').length"
    )
    if columns != (1 if width < 735 else 2):
        raise AssertionError(f"Unexpected number of columns at {width}px: {columns}")
    if os.getenv("KZ_SHOTS"):
        folder = Path(os.environ["KZ_SHOTS"])
        folder.mkdir(parents=True, exist_ok=True)
        page.screenshot(path=folder / f"{name}.png", full_page=True)


def draft_regressions(page, base, call_id, due, run):
    """Keep the real record, search and CRM. Simulate ambiguous mail and the 15 minute expiry."""
    root = page.locator("#kommunikation")
    work = root.locator(".kz-work")
    memo = work.locator("textarea")
    profile = root.locator(".kz-profile")
    dialog = root.locator("dialog[open]")
    target = work.locator("select").first
    unsaved = f"Eigene Telefonnotiz {run}"
    text = f"Anruf nach Ablauf {run}"
    endpoint = base + "index.php?module=kommunikation&action=list"
    mail = {"id": "mail:987654321", "address": 0, "name": "nora@example.org",
            "type": "assign", "job": "", "text": f"Zuordnungsentwurf {run}"}
    call = {"id": f"call:{call_id or 987654321}", "address": 720, "name": "Nora Test",
            "type": "call", "job": "", "text": "Eingehender Mobilfunkanruf"}
    saves = []
    hide_offer = False

    def fixtures(route):
        request = route.request
        if request.method != "POST":
            return route.continue_()
        payload = request.post_data_json
        if payload["op"] == "save":
            saves.append(payload)
            if payload["call"]:
                return route.fulfill(status=422, json={
                    "ok": False, "error": "Diese Anrufkarte ist nicht mehr verfuegbar."
                })
        if payload["op"] == "day" or (hide_offer and payload["op"] == "record"):
            response = route.fetch()
            body = response.json()
            data = body["data"]
            if payload["op"] == "day":
                data["tasks"].append(dict(mail, at=data["now"]))
                if not call_id and not saves:
                    data["tasks"].append(dict(call, at=data["now"]))
            else:
                data["jobs"] = [job for job in data["jobs"] if job["id"] != "angebot:730"]
            return route.fulfill(response=response, json=body)
        route.continue_()

    def interrupt():
        page.evaluate(
            """task => document.dispatchEvent(
                new CustomEvent('kommunikation:call', {detail: task})
            )""", call,
        )
        expect(work.locator("h2")).to_have_text("Eingehender Anruf")

    page.route(endpoint, fixtures)
    root.get_by_role("button", name="Aktualisieren", exact=True).click()
    item = root.locator(".kz-items button").filter(has_text=mail["text"])
    item.click()
    work.get_by_role("button", name="Kunden w\u00e4hlen").click()
    dialog.get_by_role("searchbox").fill("K-720")
    dialog.locator(".kz-results button").filter(has_text="Nora Test").click()
    target.select_option(value="angebot:730")
    interrupt()
    item.click()
    expect(profile).to_contain_text("K-720")
    expect(target).to_have_value("angebot:730")
    hide_offer = True
    interrupt()
    item.click()
    expect(work.locator(".kz-primary")).to_be_disabled()
    expect(work.locator(".kz-error")).to_be_visible()
    target.select_option(value="")
    expect(work.locator(".kz-primary")).to_be_enabled()
    hide_offer = False
    interrupt()
    item.click()
    expect(profile).to_contain_text("K-720")
    expect(target.locator("option:checked")).to_have_text("Nur zur Kundenakte")

    root.locator(".kz-search").click()
    dialog.get_by_role("searchbox").fill("K-720")
    dialog.locator(".kz-results button").filter(has_text="Nora Test").click()
    profile.get_by_role("button", name="Telefonnotiz").click()
    memo.fill(unsaved)
    interrupt()
    expect(memo).to_have_value("")
    memo.fill(text)
    target.select_option(value="angebot:730")
    work.get_by_role("checkbox").check()
    work.locator('input[type="datetime-local"]').fill(due)
    work.locator(".kz-dates select").select_option(value="710")
    work.locator(".kz-primary").click()
    work.get_by_role("button", name="Als Telefonnotiz \u00fcbernehmen").click()
    expect(work.locator("h2")).to_have_text("Telefonnotiz")
    expect(memo).to_have_value(text)
    expect(target).to_have_value("angebot:730")
    expect(work.locator('input[type="datetime-local"]')).to_have_value(due)
    expect(work.locator(".kz-dates select")).to_have_value("710")
    if len(saves) != 1 or saves[0]["call"] != int(call["id"].split(":")[1]):
        raise AssertionError("Transfer must not automatically save a second time")
    work.locator(".kz-primary").click()
    expect(root.locator(".kz-status")).to_have_text("Notiz und R\u00fcckruf gespeichert.")
    expect(root.locator(".kz-stream .kz-event").filter(has_text=text)).to_have_count(1)
    if len(saves) != 2 or saves[1] != dict(saves[0], call=0):
        raise AssertionError("The manual retry must retain the draft key and all other fields")
    root.locator(".kz-toolbar button").filter(has_text="Entw").click()
    dialog.locator(".kz-job").filter(has_text=unsaved).locator(".kz-button").click()
    expect(memo).to_have_value(unsaved)
    memo.fill("")
    root.locator(".kz-toolbar button").filter(has_text="Entw").click()
    page.once("dialog", lambda confirm: confirm.accept())
    dialog.locator(".kz-job").filter(has_text=mail["text"]).get_by_text("Verwerfen").click()
    expect(root.locator(".kz-toolbar button").filter(has_text="Entw")).to_be_hidden()
    page.unroute(endpoint, fixtures)
    print("PASS assignment interruption, unavailable job, address only, expired call transfer, separate drafts")


def exercise(page, base, call_id):
    root = page.locator("#kommunikation")
    dialog = root.locator("dialog[open]")
    profile = root.locator(".kz-profile")
    work = root.locator(".kz-work")
    memo = work.locator("textarea")
    stream = root.locator(".kz-stream")

    def search(query, name):
        root.locator(".kz-search").click()
        dialog.get_by_role("searchbox").fill(query)
        dialog.locator(".kz-results button").filter(has_text=name).click()
        expect(profile.locator("h2")).to_have_text(name)

    def save(message):
        work.locator(".kz-primary").click()
        expect(root.locator(".kz-status")).to_have_text(message)
        expect(profile.locator("h2")).to_have_text("Nora Test")

    def resume(text):
        root.locator(".kz-toolbar button").filter(has_text="Entw").click()
        draft = dialog.locator(".kz-job").filter(has_text=text)
        draft.locator("button.kz-button").click()
        expect(memo).to_have_value(text)

    def is_day(response):
        request = response.request
        return (
            request.method == "POST"
            and "module=kommunikation&action=list" in response.url
            and request.post_data_json.get("op") == "day"
        )

    with page.expect_response(is_day) as response:
        page.goto(base + "index.php?module=kommunikation&action=list", wait_until="domcontentloaded")
    day = response.value.json()["data"]
    expect(root.locator(".kz-tabs")).to_be_visible()
    tomorrow = date.fromisoformat(day["now"][:10]) + timedelta(days=1)
    due = f"{tomorrow}T10:30"
    run = uuid4().hex[:8]
    note = f"Angebot nachfassen {run}"
    wa = f"WhatsApp Einzelnotiz {run}"
    other = f"Ivo Entwurf {run}"

    search("K-720", "Nora Test")
    expect(profile).to_contain_text("K-720")
    jobs = root.locator(".kz-record > .kz-job")
    expect(jobs.filter(has_text="AN-071")).to_have_count(1)
    expect(jobs.filter(has_text="AU-098")).to_have_count(1)
    profile.get_by_role("button", name="Kontakt", exact=True).click()
    expect(dialog).to_contain_text("Nora Test")
    boxes = dialog.get_by_role("checkbox")
    expect(boxes).to_have_count(3)
    for box in boxes.all():
        box.check()
    dialog.get_by_role("button", name="Freigaben speichern").click()
    expect(root.locator(".kz-status")).to_have_text("Freigaben gespeichert.")
    profile.get_by_role("button", name="Kontakt", exact=True).click()
    expect(boxes).to_have_count(3)
    for box in boxes.all():
        expect(box).to_be_checked()
    page.keyboard.press("Escape")
    expect(dialog).to_have_count(0)

    profile.get_by_role("button", name="Interne Notiz").click()
    job = work.locator("select").first
    offer = job.locator("option").filter(has_text="AN-071").get_attribute("value")
    job.select_option(value=offer)
    memo.fill(note)
    work.get_by_role("checkbox").check()
    work.locator('input[type="datetime-local"]').fill(due)
    work.locator(".kz-dates select").select_option(value="710")
    layout(page, root, "desktop", 1600, 1000)
    layout(page, root, "mobile", 390, 844)
    page.set_viewport_size({"width": 1600, "height": 1000})

    if call_id:
        call = next((t for t in day["tasks"] if t["id"] == f"call:{call_id}"), None)
        if not call or call["address"] != 720 or call["type"] != "call":
            raise AssertionError("KZ_TEST_CALL must reference an open call for Nora Test")
        page.evaluate(
            """task => document.dispatchEvent(
                new CustomEvent('kommunikation:call', {detail: task})
            )""",
            call,
        )
        expect(work.locator("h2")).to_have_text("Eingehender Anruf")
        expect(memo).to_have_value("")
        resume(note)

    search("Ivo Test", "Ivo Test")
    profile.get_by_role("button", name="Interne Notiz").click()
    expect(memo).to_have_value("")
    memo.fill(other)
    resume(note)
    expect(profile.locator("h2")).to_have_text("Nora Test")
    expect(job).to_have_value(offer)
    expect(work.locator('input[type="datetime-local"]')).to_have_value(due)
    expect(work.locator(".kz-dates select")).to_have_value("710")
    save("Notiz und R\u00fcckruf gespeichert.")
    expect(stream).to_contain_text(note)
    scope = root.locator(".kz-record select")
    order = scope.locator("option").filter(has_text="AU-098").get_attribute("value")
    scope.select_option(value=order)
    expect(stream).not_to_contain_text(note)
    scope.select_option(value=offer)
    expect(stream).to_contain_text(note)

    profile.get_by_role("button", name="WhatsApp-Notiz").click()
    expect(memo).to_have_value("")
    memo.fill(wa)
    save("Notiz gespeichert.")
    expect(stream.locator(".kz-event").filter(has_text=wa)).to_have_count(1)
    expect(stream).not_to_contain_text(other)
    resume(other)
    expect(profile.locator("h2")).to_have_text("Ivo Test")
    memo.fill("")
    expect(root.locator(".kz-toolbar button").filter(has_text="Entw")).to_be_hidden()
    print("PASS search, jobs, consent, note, reminder, history, WhatsApp, drafts, desktop, mobile")
    print("PASS call interruption" if call_id else "SKIP call interruption (KZ_TEST_CALL unset)")
    draft_regressions(page, base, call_id, due, run)


def main():
    base = os.environ["KZ_TEST_URL"].rstrip("/") + "/"
    if not re.fullmatch(r"http://(?:127\.0\.0\.1|localhost)(?::[0-9]+)?/www/", base):
        raise ValueError("KZ_TEST_URL must be a local HTTP /www/ URL")
    call_id = int(os.getenv("KZ_TEST_CALL") or 0)
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        context = browser.new_context(viewport={"width": 1600, "height": 1000}, service_workers="block")
        context.route("**/*", lambda route: route.continue_()
                      if urlsplit(route.request.url).netloc == urlsplit(base).netloc else route.abort())
        context.add_cookies([{
            "name": "PHPSESSID", "value": os.environ["KZ_TEST_SESSION"], "url": base,
        }])
        try:
            exercise(context.new_page(), base, call_id)
        finally:
            context.close()
            browser.close()


if __name__ == "__main__":
    main()
