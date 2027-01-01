"""Real UI actions against disposable OpenXE fixtures, seeded once per run."""

import os
import re
from urllib.parse import urlsplit
from uuid import uuid4

from playwright.sync_api import expect, sync_playwright


SUBJECT = "Testfall Zuordnung"
REMINDER = "Testfall Telefon"
MODULE = "index.php?module=kommunikation&action=list"


def exercise(page, base):
    root = page.locator("#kommunikation")
    items = root.locator(".kz-items .kz-item")
    work = root.locator(".kz-work")
    events = root.locator(".kz-stream .kz-event")
    profile = root.locator(".kz-profile")
    status = root.locator(".kz-status")

    def response_for(op):
        return page.expect_response(
            lambda r: r.url == base + MODULE and r.request.method == "POST"
            and r.request.post_data_json.get("op") == op,
            timeout=10000,
        )

    def save(op, button, message):
        with response_for(op) as result:
            work.get_by_role("button", name=button, exact=True).click()
        response = result.value
        if not response.ok:
            raise AssertionError(f"{op}: HTTP {response.status}")
        body = response.json()
        if not body.get("ok"):
            raise AssertionError(f"{op}: {body.get('error', 'OpenXE request failed')}")
        payload = response.request.post_data_json
        if payload["address"] != 720:
            raise AssertionError(f"{op}: Expected fixture address 720")
        expect(status).to_have_text(message)
        expect(profile).to_contain_text("K-720")
        return payload

    with response_for("day") as result:
        page.goto(base + MODULE, wait_until="domcontentloaded")
    day = result.value.json()["data"]
    if day["employee"] != 710:
        raise AssertionError("Session must belong to fixture employee 710")
    # Tomorrow's reminders disappear from the worklist, so move within today.
    due = day["now"][:10] + "T23:59"
    if day["now"][11:16] >= "23:58":
        raise AssertionError("Too late to postpone within today. Reseed after Berlin midnight.")
    mail = items.filter(has_text=SUBJECT)
    reminder = items.filter(has_text=REMINDER)
    expect(mail, "Seed exactly one incoming mail with subject 'Testfall Zuordnung'").to_have_count(1)
    expect(reminder, "Seed one overdue reminder 'Testfall Telefon' for employee 710").to_have_count(1)
    expect(reminder.locator(".kz-urgent")).to_be_visible()
    expect(reminder.locator(".kz-urgent")).to_have_text("\u00dcberf\u00e4llig")

    mail.click()
    expect(work.locator("h2")).to_have_text("Antwort offen")
    expect(work).to_contain_text("nora@example.org")
    expect(profile).to_contain_text("Nora Test")
    expect(profile).to_contain_text("K-720")
    expect(events.filter(has_text=SUBJECT).filter(has_text="Antwort offen")).to_have_count(1)
    expect(work.get_by_role("button", name="Vorgang verkn\u00fcpfen")).to_be_disabled()
    work.locator("select").select_option(value="angebot:730")
    reminder.click()
    mail.click()
    expect(work.locator("select")).to_have_value("angebot:730")
    work.get_by_role("button", name="Als beantwortet markieren").click()
    expect(status).to_contain_text("zuerst den Vorgang")
    assignment = save("assign", "Vorgang verkn\u00fcpfen", "E-Mail zugeordnet.")
    if assignment["job"] != "angebot:730":
        raise AssertionError("E-mail assignment must link Nora's AN-071")
    expect(mail.locator(".kz-reply")).to_have_text("Antwort offen")
    expect(work.locator("h2")).to_have_text("Antwort offen")
    expect(work).to_contain_text("AN-071")
    history = events.filter(has_text=SUBJECT).filter(has_text="AN-071")
    expect(history.filter(has_text="Antwort offen")).to_have_count(1)
    answer = save("answer", "Als beantwortet markieren", "Antwort best\u00e4tigt.")
    if (answer["id"], answer["job"]) != (assignment["id"], assignment["job"]):
        raise AssertionError("Answer does not match the assigned message and job")
    expect(mail).to_have_count(0)
    expect(history.filter(has_text="Beantwortet")).to_have_count(1)

    archive = items.filter(has_text="Testfall Archivetikett")
    archive.click()
    expect(work.locator("h2")).to_have_text("E-Mail zuordnen")
    expect(work).to_contain_text("nur im Verlauf")
    expect(work.locator("select")).to_have_value("")
    save("assign", "Zuordnung speichern", "E-Mail zugeordnet.")
    expect(archive).to_have_count(0)
    expect(events.filter(has_text="Testfall Archivetikett").filter(has_text="Archiviert")).to_have_count(1)
    print("PASS automatic customer, optional job, saved selection, archive without reply task")

    reminder.click()
    expect(work.locator(".kz-message")).to_contain_text(REMINDER)
    expect(profile).to_contain_text("K-720")
    run = uuid4().hex[:8]
    reason = f"Termin abgestimmt {run}"
    outcome = f"Kundin erreicht {run}"
    work.get_by_role("checkbox").check()
    work.locator('input[type="datetime-local"]').fill(due)
    work.locator("textarea").fill(reason)
    moved = save("postpone", "Termin speichern", "R\u00fcckruf verschoben.")
    expect(reminder.locator("time")).to_contain_text("23:59")
    expect(reminder.locator(".kz-urgent")).to_have_count(0)
    expect(events.filter(has_text=reason)).to_contain_text("23:59")
    expect(work.get_by_role("checkbox")).not_to_be_checked()
    work.locator("textarea").fill(outcome)
    closed = save("complete", "R\u00fcckruf erledigen", "R\u00fcckruf erledigt.")
    if closed["id"] != moved["id"] or closed["expected"] != moved["due"] + ":00":
        raise AssertionError("Completion must reference the rescheduled reminder and time")
    expect(reminder).to_have_count(0)
    expect(events.filter(has_text=outcome)).to_have_count(1)
    expect(events.filter(has_text=reason)).to_have_count(1)


def main():
    base = os.environ["KZ_TEST_URL"].rstrip("/") + "/"
    if not re.fullmatch(r"http://(?:127\.0\.0\.1|localhost)(?::[0-9]+)?/www/", base):
        raise ValueError("KZ_TEST_URL must be a local HTTP /www/ URL")
    errors = []

    def console(message):
        if message.type != "error":
            return
        location = message.location.get("url", "")
        if message.text.startswith("Failed to load resource") and "kommunikation" not in location:
            return
        errors.append(f"Console {urlsplit(location).path}: {message.text[:300]}")

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        context = browser.new_context(viewport={"width": 1600, "height": 1000}, service_workers="block")
        context.route("**/*", lambda route: route.continue_()
                      if urlsplit(route.request.url).netloc == urlsplit(base).netloc else route.abort())
        context.add_cookies([{
            "name": "PHPSESSID", "value": os.environ["KZ_TEST_SESSION"], "url": base,
        }])
        page = context.new_page()
        page.on("pageerror", lambda error: errors.append(f"Page error: {error.message[:300]}"))
        page.on("console", console)
        page.set_default_timeout(10000)
        try:
            exercise(page, base)
        finally:
            context.close()
            browser.close()
            if errors:
                raise AssertionError("OpenXE browser errors:\n" + "\n".join(dict.fromkeys(errors)))
    print("PASS mail assignment, separate answer, overdue reminder, postpone, completion, history, browser errors")


if __name__ == "__main__":
    main()
