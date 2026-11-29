"""Verify the keyboard controls and persisted resume point for a real recording."""

import re
import secrets
import sys
from pathlib import Path

from playwright.sync_api import expect, sync_playwright

from admission_http import Session, chapter, create_cohort, create_member, create_tenant, enroll, require_test_database, revision


MEDIA_URL = "https://recordings.example.test/keyboard.webm"
LESSON = "Recorded keyboard lesson"


def activate(page, target):
    expect(target).to_be_visible()
    for _ in range(100):
        if target.evaluate("node => node === document.activeElement"):
            page.keyboard.press("Enter")
            return
        page.keyboard.press("Tab")
    raise AssertionError(f"Could not reach {target} by Tab")


def seed(origin):
    require_test_database()
    suffix = secrets.token_hex(4)
    tenant, password = f"recording-{suffix}", secrets.token_hex(18)
    create_tenant(tenant, password)
    admin = Session(origin)
    admin.login(tenant, "admin@example.test", password)
    course = admin.call("/api/courses", "POST", {"slug": "keyboard-recording"}, 201)["id"]
    recorded = dict(chapter(LESSON, "Synthetic recording for keyboard navigation."),
                    kind="recorded", media_url=MEDIA_URL, duration_seconds=12, required_seconds=12)
    url = f"/api/courses/{course}/revisions"
    draft = admin.call(url, "POST", dict(revision("Recording practice", recorded), minimum_study_seconds=12), 201)
    version = admin.call(f"{url}/{draft['id']}/publish", "POST", {"edit_version": 1})
    cohort = create_cohort(admin, course, "keyboard-recording-december", 4)["id"]
    learners = []
    for width in (1440, 390):
        name = f"viewer-{width}"
        client, _ = create_member(admin, origin, tenant, password, name, ["learner"])
        enrollment = enroll(client, cohort, f"recording-{width}")["id"]
        learners.append((width, f"{name}@example.test", client, enrollment))
    return tenant, password, version["chapters"][0]["id"], learners


def run(origin, evidence):
    tenant, password, chapter_id, learners = seed(origin)
    media = (Path(__file__).parent / "fixtures" / "keyboard-recording.webm").read_bytes()

    def supply_video(route):
        requested = re.fullmatch(r"bytes=(\d+)-(\d*)", route.request.headers.get("range", ""))
        headers = {"Accept-Ranges": "bytes"}
        if requested:
            start = int(requested[1])
            end = min(int(requested[2]), len(media) - 1) if requested[2] else len(media) - 1
            if start > end:
                route.fulfill(status=416, headers={**headers, "Content-Range": f"bytes */{len(media)}"})
                return
            headers["Content-Range"] = f"bytes {start}-{end}/{len(media)}"
            route.fulfill(status=206, content_type="video/webm", headers=headers, body=media[start:end + 1])
        else:
            route.fulfill(status=200, content_type="video/webm", headers=headers, body=media)

    with sync_playwright() as playwright:
        browser = playwright.chromium.launch(channel="chrome", headless=True)
        for width, email, learner, enrollment in learners:
            page = browser.new_page(viewport={"width": width, "height": 850})
            errors = []
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.route(MEDIA_URL, supply_video)
            page.goto(origin)
            page.get_by_label("学习空间代码").fill(tenant)
            page.get_by_label("邮箱").fill(email)
            page.get_by_label("密码").fill(password)
            activate(page, page.get_by_role("button", name="登录", exact=True))
            activate(page, page.get_by_role("button", name="开始学习", exact=True))
            heading = page.get_by_role("heading", name=LESSON, exact=True)
            video = page.locator(f'video[aria-label="录播播放器：{LESSON}"]')
            expect(heading).to_be_focused()
            page.keyboard.press("Tab")
            expect(video).to_be_focused()
            expect(video).to_have_accessible_description(re.compile("左右方向键跳转 5 秒"))
            page.wait_for_function("() => document.querySelector('video').readyState >= 1")
            page.keyboard.press("Space")
            page.wait_for_function("() => document.querySelector('video').currentTime >= 2.2")
            with page.expect_response(lambda response: response.request.method == "POST" and response.url.endswith("/intervals")) as receipt:
                page.keyboard.press("Enter")
            assert receipt.value.status == 201, receipt.value.text()
            played = receipt.value.request.post_data_json
            assert played["start_second"] == 0 and 2 <= played["end_second"] < 5, played
            paused = video.evaluate("node => ({paused: node.paused, time: node.currentTime})")
            assert paused["paused"], paused
            for key, target in [("ArrowRight", paused["time"] + 5), ("ArrowLeft", paused["time"])]:
                page.keyboard.press(key)
                page.wait_for_function("expected => { const v = document.querySelector('video'); return !v.seeking && Math.abs(v.currentTime - expected) < 0.2; }", arg=target)
            resume_url = f"/api/study/resume/{enrollment}"
            saved = learner.call(resume_url)["chapter"]
            assert saved["chapter_id"] == chapter_id and saved["resume_second"] == played["end_second"], saved
            progress = learner.call(f"/api/study/enrollments/{enrollment}")
            assert progress["studied_seconds"] == played["end_second"], progress
            activate(page, page.get_by_role("button", name="我的报名", exact=True))
            activate(page, page.get_by_role("button", name="继续学习", exact=True))
            expect(heading).to_be_focused()
            page.wait_for_function("expected => { const v = document.querySelector('video'); return v.readyState >= 1 && !v.seeking && v.paused && Math.abs(v.currentTime - expected) < 0.1; }", arg=saved["resume_second"])
            page.keyboard.press("Tab")
            expect(video).to_be_focused()
            assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth")
            assert not errors, errors
            if evidence:
                page.screenshot(path=evidence / f"recorded-resume-{width}.png", full_page=True)
            print(f"{width}px keyboard playback, pause and seek; API and player resumed at second {saved['resume_second']}")
            page.context.close()
        browser.close()


if __name__ == "__main__":
    run(sys.argv[1], Path(sys.argv[2]) if len(sys.argv) > 2 else None)
