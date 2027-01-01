"""Verify the global OpenXE call card. Requires a fresh call (less than 90 s old)."""

import os
import re
from datetime import date, timedelta
from pathlib import Path
from urllib.parse import urlsplit

from playwright.sync_api import expect, sync_playwright


ADDRESS = "index.php?module=adresse&action=brief&id=720"
LIST = "index.php?module=kommunikation&action=list"
POLL = "index.php?module=kommunikation&action=phone"


def shot(page, name):
    if os.getenv("KZ_SHOTS"):
        folder = Path(os.environ["KZ_SHOTS"])
        folder.mkdir(parents=True, exist_ok=True)
        page.screenshot(path=folder / f"{name}.png", full_page=False)


def exercise(context, base, call_id):
    page = context.new_page()
    field = page.locator("#supersearch-input")
    card = page.locator("#kommunikation-anruf")

    def type_before_poll(route):
        # Only gate the first outgoing request. The server supplies the real card.
        nonlocal field
        if not field.is_visible() or not field.is_editable():
            page.evaluate("""() => {
                const input = document.createElement('input');
                input.id = 'kz-test-field';
                document.body.prepend(input);
            }""")
            field = page.locator("#kz-test-field")
        field.fill("N")
        expect(field).to_be_focused()
        route.continue_()

    page.route(base + POLL, type_before_poll, times=1)
    with page.expect_response(base + POLL, timeout=15000) as incoming:
        page.goto(base + ADDRESS, wait_until="domcontentloaded")
    response = incoming.value
    if response.request.method != "POST" or response.request.post_data_json != {"op": "poll"}:
        raise AssertionError("Expected the real call polling POST")
    if not response.ok:
        raise AssertionError(f"OpenXE call poll failed with HTTP {response.status}")
    result = response.json()
    if not result.get("ok"):
        raise AssertionError(result.get("error", "Polling rejected"))
    task_id = f"call:{call_id}"
    task = next((t for t in result["data"] if t["id"] == task_id), None)
    if not task or task["address"] != 720 or task["type"] != "call":
        raise AssertionError(f"Expected fresh {task_id} for Nora Test in the first poll (90 s expiry)")
    menu = page.locator(f'a[href$="{LIST}&address=720"]').filter(has_text="Kommunikation")
    expect(menu.first, "Missing direct communication link for address 720").to_be_attached()
    expect(card).to_be_visible()
    expect(card.locator("strong")).to_have_text("Nora Test")
    expect(card.locator("p")).to_have_text(task["context"])
    expect(card.locator("p")).to_contain_text("AN-071")
    expect(card.locator("p")).to_contain_text("AU-098")
    expect(field).to_be_focused()
    expect(field).to_have_value("N")
    shot(page, "anrufkarte")

    # The card uses noopener, so observe the browser context, not window.opener.
    with context.expect_page() as opened:
        card.get_by_role("button", name="Zur Gespr\u00e4chsnotiz").click()
    desk = opened.value
    expect(desk).to_have_url(base + LIST + f"&call={call_id}")
    expect(page).to_have_url(base + ADDRESS)
    expect(field).to_have_value("N")
    root = desk.locator("#kommunikation")
    work = root.locator(".kz-work")
    expect(root).to_have_attribute("data-call", str(call_id))
    expect(work.locator("h2")).to_have_text("Eingehender Anruf")
    expect(root.locator(".kz-profile")).to_contain_text("K-720")
    expect(root.locator('.kz-item[aria-current="true"]')).to_contain_text("Nora Test")
    work.get_by_role("button", name="Verpasst \u00b7 R\u00fcckruf").click()
    expect(work.locator("textarea")).to_have_value("Anruf verpasst")
    expect(work.get_by_role("checkbox")).to_be_checked()
    appointment = work.locator('input[type="datetime-local"]')
    today = date.fromisoformat(appointment.get_attribute("min")[:10])
    due = f"{today + timedelta(days=1)}T11:30"
    appointment.fill(due)
    work.locator(".kz-dates select").select_option(value="710")
    shot(desk, "anruf-rueckruf")

    def operation(op):
        return desk.expect_response(
            lambda r: r.url == base + LIST and r.request.method == "POST"
            and r.request.post_data_json.get("op") == op,
            timeout=10000,
        )

    with operation("day") as refreshed:
        with operation("save") as saved:
            work.get_by_role("button", name="Notiz und R\u00fcckruf speichern").click()
        payload = saved.value.request.post_data_json
        expected = {
            "address": 720, "call": call_id, "text": "Anruf verpasst", "channel": "phone",
            "owner": 710, "due": due.replace("T", " "),
        }
        if any(payload.get(key) != value for key, value in expected.items()):
            raise AssertionError("Save payload does not match the call, customer, note and appointment")
        result = saved.value.json()
        if not result.get("ok"):
            raise AssertionError(result.get("error", "Call save rejected"))
        if not result["data"].get("note") or not result["data"].get("due"):
            raise AssertionError("OpenXE did not create both a CRM note and a reminder")
    if any(t["id"] == task_id for t in refreshed.value.json()["data"]["tasks"]):
        raise AssertionError(f"Closed {task_id} still in the refreshed worklist")
    expect(root.locator(".kz-status")).to_have_text("Notiz und R\u00fcckruf gespeichert.")
    expect(root.locator(".kz-profile")).to_contain_text("K-720")
    expect(root.locator(".kz-stream .kz-event").filter(has_text="Anruf verpasst").first).to_be_visible()
    expect(field).to_have_value("N")
    print("PASS address menu, real poll, context, focus, new tab, missed call, note, reminder, task closure")


def main():
    base = os.environ["KZ_TEST_URL"].rstrip("/") + "/"
    if not re.fullmatch(r"http://(?:127\.0\.0\.1|localhost)(?::[0-9]+)?/www/", base):
        raise ValueError("KZ_TEST_URL must be a local HTTP /www/ URL")
    call_id = int(os.environ["KZ_TEST_CALL"])
    if call_id < 1:
        raise ValueError("KZ_TEST_CALL must be a positive numeric ID")
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        context = browser.new_context(viewport={"width": 1600, "height": 1000}, service_workers="block")
        context.route("**/*", lambda route: route.continue_()
                      if urlsplit(route.request.url).netloc == urlsplit(base).netloc else route.abort())
        context.add_cookies([{
            "name": "PHPSESSID", "value": os.environ["KZ_TEST_SESSION"], "url": base,
        }])
        try:
            exercise(context, base, call_id)
        finally:
            context.close()
            browser.close()


if __name__ == "__main__":
    main()
