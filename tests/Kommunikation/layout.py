"""Offline Chromium layout check. Optional screenshot path via KZ_LAYOUT_SHOT."""

import os
from pathlib import Path

from playwright.sync_api import expect, sync_playwright


WWW = Path(__file__).resolve().parents[2] / "www"
WIDTHS = (3840, 2560, 2000, 1920, 1366, 768, 390)


def setup(page, dark):
    page.set_content('<!doctype html><body style="margin:0"><div id="kommunikation" data-mailbox="1"></div>')
    page.add_style_tag(path=WWW / "css/kommunikation.css")
    page.evaluate(r"""dark => {
        document.documentElement.classList.toggle('openXeDarkMode', dark);
        const customer = {id: 42, name: 'Testbetrieb Nord', number: 'TEST-42', email: 'test@example.org'};
        const at = '2026-04-15 10:30:00';
        const responses = {
            day: {
                now: at, employee: 1, owners: [{id: 1, name: 'Team Test'}],
                rights: {write: true, mail: true, remind: true},
                tasks: Array.from({length: 24}, (_, i) => ({
                    id: 'mail:' + (i + 1), type: i % 2 ? 'reply' : 'assign', address: customer.id,
                    name: i ? 'Testbetrieb ' + i : customer.name, at,
                    text: i ? 'Musteranfrage zum Liefertermin' :
                        'Testnachricht zum Musterauftrag 42\n\n' +
                        'Bitte den Liefertermin der Musterteile im Testauftrag kontrollieren. '.repeat(60)
                }))
            },
            record: {
                customer, allowed: {mail: true, wa: true},
                jobs: [{id: 'order:42', title: 'Musterauftrag 42', status: 'Offen'}],
                history: Array.from({length: 32}, (_, i) => ({
                    at, channel: 'document', title: 'Testbeleg ' + (32 - i), source: 'Testsystem',
                    text: 'Musterteile erfasst', url: 'index.php?module=auftrag&action=edit&id=42'
                }))
            },
            search: [customer]
        };
        const candidate = {peer: 'test@example.org', name: 'Testbetrieb', version: 'v1', project: 7,
            choices: {7: 'Testprojekt'}, editable: ['strasse', 'plz', 'ort', 'land', 'telefon', 'mobil']};
        window.candidate = {...candidate, signature: {strasse: 'Musterweg 14', plz: '01234', ort: 'Testort',
            land: 'DE', telefon: '030 23125 001', fax: 'unbekannt'}};
        for (const [i, proposal] of [window.candidate,
                {...candidate, existing: true, editable: ['mobil', 'telefon'],
                    signature: {mobil: '0152 28817387', ort: 'Geschuetzt'}},
                candidate, {...candidate, existing: true, editable: []}].entries()) {
            Object.assign(responses.day.tasks[i + 1], {address: 0, type: 'assign', candidate: proposal,
                text: 'test@example.org\nAnfrage\nViele Gruesse\nTestbetrieb\nMusterweg 14\n01234 Testort'});
        }
        window.submissions = [];
        window.tasks = responses.day.tasks;
        window.fetch = async (_, options) => {
            const payload = JSON.parse(options.body);
            const {op} = payload;
            if (op === 'mailCustomer' || op === 'answer') {
                window.submissions.push(payload);
                return Response.json({ok: false, error: 'Testfehler'});
            }
            return Response.json({ok: op in responses, data: responses[op]});
        };
    }""", dark)
    page.add_script_tag(path=WWW / "js/kommunikation.js")


def check_layout(page, width, state):
    root = page.locator("#kommunikation")
    overflow = root.evaluate("""root => [document.documentElement, root, ...root.querySelectorAll(
        '.kz-panel,.kz-body,.kz-work,.kz-record,.kz-toolbar,.kz-list,.kz-message,.kz-field,.kz-signature'
    )].filter(el => el.scrollWidth > el.clientWidth + 1).map(el => el.className || el.tagName)""")
    assert not overflow, (width, state, overflow)
    if state == "signature":
        assert root.locator(".kz-signature thead th").nth(1).bounding_box()["width"] <= 175
        return
    record = root.locator(".kz-record").bounding_box()
    panel = root.locator(".kz-panel").bounding_box()
    if state == "record":
        expect(root.locator(".kz-work")).to_have_count(0)
        assert record["width"] >= panel["width"] - 45, (width, record)
        return
    work = root.locator(".kz-work").bounding_box()
    if width >= 1382:
        assert work["x"] < width / 2 < work["x"] + work["width"] <= record["x"]
        assert abs(work["y"] - record["y"]) <= 1
        assert 1.25 < work["width"] / record["width"] < 1.75, (width, work, record)
        assert root.locator(".kz-record").evaluate(
            "el => getComputedStyle(el).overflowY === 'auto' && el.scrollHeight > el.clientHeight"
        )
        if state == "assign":
            assert root.locator(".kz-work .kz-message").evaluate("el => el.scrollHeight > el.clientHeight")
            submit = root.locator(".kz-work .kz-primary").bounding_box()
            assert submit["y"] + submit["height"] <= page.viewport_size["height"]
            search = root.locator(".kz-search").bounding_box()
            mailbox = root.locator(".kz-toolbar a").bounding_box()
            assert 0 < mailbox["x"] - search["x"] - search["width"] <= 24
            assert root.locator(".kz-event").first.evaluate("""entry =>
                entry.querySelector('time').getBoundingClientRect().left -
                entry.querySelector('b').getBoundingClientRect().right <= 24
            """)
    elif width == 1366:
        assert record["x"] + record["width"] <= work["x"]
    else:
        assert work["y"] + work["height"] <= record["y"]
        queue = root.locator(".kz-list").bounding_box()
        if width == 390:
            assert queue["y"] + queue["height"] <= panel["y"]
        else:
            assert queue["x"] + queue["width"] <= panel["x"]


def check_signature(page, width):
    tasks = page.locator(".kz-items .kz-item")
    work = page.locator(".kz-work")
    fields = work.locator("table.kz-signature")
    rows = fields.locator("tbody tr[data-key]")
    header = fields.locator("thead input[type=checkbox]")
    checked = fields.locator("tbody input[type=checkbox]:checked")
    submit = work.locator(".kz-primary")

    def value(key):
        return fields.locator(f"tbody tr[data-key={key}]").locator("input:not([type=checkbox]), select")

    def checkbox(key):
        return fields.locator(f"tbody tr[data-key={key}] input[type=checkbox]")

    tasks.nth(1).click()
    expect(rows).to_have_count(6)
    expect(checked).to_have_count(0)
    expect(submit).to_have_count(1)
    expect(submit).to_contain_text("E-Mail freigeben")
    check_layout(page, width, "signature")
    expect(value("plz")).to_have_value("01234")
    expect(fields.locator("tr[data-key=ort] small")).to_have_text("Signatur")
    expect(fields.get_by_role("checkbox", name="Telefon \u00fcbernehmen", exact=True)).to_be_visible()
    expect(checkbox("mobil")).to_be_disabled()
    expect(value("telefon")).to_have_attribute("maxlength", "64")
    expect(value("strasse")).to_have_attribute("maxlength", "255")
    header.check()
    expect(checked).to_have_count(5)
    expect(checkbox("mobil")).not_to_be_checked()
    header.uncheck()
    expect(checked).to_have_count(0)
    expect(value("plz")).to_have_value("01234")
    checkbox("plz").check()
    expect(header).to_have_js_property("indeterminate", True)
    value("telefon").fill("030 00000")
    expect(checkbox("telefon")).to_be_checked()
    value("telefon").fill("")
    expect(checkbox("telefon")).not_to_be_checked()
    expect(checkbox("telefon")).to_be_disabled()
    value("ort").fill(" Teststadt ")
    value("land").select_option("AT")
    value("mobil").fill("0152 28817386")
    expect(checked).to_have_count(4)
    tasks.nth(2).click()
    expect(rows).to_have_count(2)
    expect(checked).to_have_count(0)
    expect(value("mobil")).to_have_value("0152 28817387")
    value("telefon").fill("030 12345")
    tasks.nth(3).click()
    expect(rows).to_have_count(6)
    expect(checked).to_have_count(0)
    value("strasse").fill("Testweg 1")
    value("telefon").fill("030 22222")
    checkbox("telefon").uncheck()
    tasks.nth(4).click()
    expect(fields).to_have_count(0)
    expect(submit).to_contain_text("E-Mail freigeben")
    tasks.nth(1).click()
    expect(value("telefon")).to_have_value("")
    expect(value("land")).to_have_value("AT")
    expect(fields.locator("tr[data-key=ort] small")).to_have_text("Bearbeitet")
    expect(fields.locator("tr[data-key=mobil] small")).to_have_text("Manuell")
    expect(checked).to_have_count(4)
    assert page.evaluate("window.submissions") == []
    submit.click()
    expect(page.locator(".kz-status")).to_have_text("Testfehler")
    assert page.evaluate("window.submissions") == [{
        "op": "mailCustomer", "address": 0, "id": 2, "name": "Testbetrieb", "version": "v1",
        "project": 7, "enableMail": True, "signature": {"plz": "01234", "ort": "Teststadt", "land": "AT"},
        "manual": {"mobil": "0152 28817386"}
    }]
    tasks.nth(2).click()
    expect(value("telefon")).to_have_value("030 12345")
    expect(checkbox("telefon")).to_be_checked()
    submit.click()
    expect(page.locator(".kz-status")).to_have_text("Testfehler")
    assert page.evaluate("window.submissions[1].signature") == {}
    assert page.evaluate("window.submissions[1].manual") == {"telefon": "030 12345"}
    tasks.nth(3).click()
    expect(value("telefon")).to_have_value("030 22222")
    expect(checkbox("telefon")).not_to_be_checked()
    submit.click()
    expect(page.locator(".kz-status")).to_have_text("Testfehler")
    assert page.evaluate("window.submissions[2].signature") == {}
    assert page.evaluate("window.submissions[2].manual") == {"strasse": "Testweg 1"}
    tasks.nth(1).click()
    page.evaluate("window.candidate.version = 'v2'")
    page.get_by_text("Aktualisieren", exact=True).click()
    expect(value("telefon")).to_have_value("030 23125 001")
    expect(value("land")).to_have_value("DE")
    expect(value("mobil")).to_have_value("")
    expect(checked).to_have_count(0)
    # The server saved a customer but the client did not receive the response.
    checkbox("plz").check()
    submit.click()
    expect(page.locator(".kz-status")).to_have_text("Testfehler")
    page.evaluate("Object.assign(window.tasks[1], {address: 42, type: 'reply', candidate: null})")
    page.get_by_text("Aktualisieren", exact=True).click()
    page.get_by_role("button", name="Als beantwortet markieren").click()
    expect(page.locator(".kz-status")).to_have_text("Testfehler")
    assert page.evaluate("window.submissions.at(-1).op") == "answer"
    tasks.nth(3).click()
    expect(value("strasse")).to_have_value("Testweg 1")


def run():
    with sync_playwright() as playwright:
        browser = playwright.chromium.launch()
        errors = []
        for dark in (False, True):
            for width in WIDTHS:
                page = browser.new_page(viewport={"width": width, "height": max(844, width * 9 // 16)})
                page.route("**/*", lambda route: route.abort())
                page.on("pageerror", lambda error: errors.append(str(error)))
                setup(page, dark)
                page.locator(".kz-work select").select_option("order:42")
                check_layout(page, width, "assign")
                if dark and width == 2000 and os.getenv("KZ_LAYOUT_SHOT"):
                    page.locator("#kommunikation").screenshot(path=os.environ["KZ_LAYOUT_SHOT"])
                page.get_by_role("button", name="Interne Notiz").click()
                page.locator(".kz-work input[type=checkbox]").check()
                expect(page.locator(".kz-dates")).to_be_visible()
                check_layout(page, width, "note")
                page.locator(".kz-search").click()
                page.get_by_role("searchbox").fill("Test")
                page.locator(".kz-results button").click()
                expect(page.locator(".kz-record")).to_be_visible()
                check_layout(page, width, "record")
                check_signature(page, width)
                assert not errors, errors
                page.close()
        browser.close()
        print(f"PASS: {len(WIDTHS)} widths x 2 themes x 4 states")


if __name__ == "__main__":
    run()
