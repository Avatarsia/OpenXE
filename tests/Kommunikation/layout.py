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
        window.fetch = async (_, options) => {
            const {op} = JSON.parse(options.body);
            return Response.json({ok: op in responses, data: responses[op]});
        };
    }""", dark)
    page.add_script_tag(path=WWW / "js/kommunikation.js")


def check_layout(page, width, state):
    root = page.locator("#kommunikation")
    overflow = root.evaluate("""root => [document.documentElement, root, ...root.querySelectorAll(
        '.kz-panel,.kz-body,.kz-work,.kz-record,.kz-toolbar,.kz-list,.kz-message,.kz-field'
    )].filter(el => el.scrollWidth > el.clientWidth + 1).map(el => el.className || el.tagName)""")
    assert not overflow, (width, state, overflow)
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
                assert not errors, errors
                page.close()
        browser.close()
        print(f"PASS: {len(WIDTHS)} widths x 2 themes x 3 states")


if __name__ == "__main__":
    run()
