"""Check course metadata and answer-saving feedback against real MySQL data in Chrome."""

from datetime import datetime, timedelta, timezone
import json
import os
from pathlib import Path
import re
import secrets
import sys

from playwright.sync_api import expect, sync_playwright

from admission_http import Session, chapter, create_cohort, create_member, create_tenant, enroll, require_test_database, revision
from enterprise_seats import publish
from exams_http import publish_paper, schedule


def run(origin, evidence):
    require_test_database()
    tenant = "catalog-exam-" + secrets.token_hex(5)
    other_tenant = "other-catalog-" + secrets.token_hex(5)
    password = secrets.token_hex(16)
    for key in (tenant, other_tenant):
        create_tenant(key, password)
    admin = Session(origin)
    admin.login(tenant, "admin@example.test", password)
    other = Session(origin)
    other.login(other_tenant, "admin@example.test", password)
    publish(other, "other-tenant-course")
    course = publish(admin, "operations-course")
    newer = revision("Published operations course", chapter("Reading", "Synthetic material"),
                     dict(chapter("Practice", "Synthetic exercise"), duration_seconds=300, required_seconds=300))
    revisions = f"/api/courses/{course}/revisions"
    latest = admin.call(revisions, "POST", newer, 201)
    admin.call(f"{revisions}/{latest['id']}/publish", "POST", {"edit_version": 1})
    admin.call(revisions, "POST", dict(newer, title="Unpublished course revision"), 201)
    admin.call("/api/courses", "POST", {"slug": "draft-only-course"}, 201)
    cohort = create_cohort(admin, course, "operations-exam", 2, revision_id=latest["id"])["id"]
    paper = publish_paper(admin, course, "Operations paper", [dict(name="Written questions", draw=5, points=20,
        questions=[dict(kind="written", prompt=f"Describe operational step {number}.", rubric="Specific steps") for number in range(1, 6)])])
    now = datetime.now(timezone.utc)
    sitting = schedule(admin, cohort, paper["id"], "Operations written test", now - timedelta(minutes=1), now + timedelta(hours=1))
    receipts = []
    expected_answer = "Read the handover and confirm the outstanding checks."

    with sync_playwright() as pw:
        browser = pw.chromium.launch(channel=os.getenv("LEARNING_BROWSER_CHANNEL", "chrome"))
        for width in (1440, 390):
            username = f"learner-{width}"
            learner, _ = create_member(admin, origin, tenant, password, username, ["learner"])
            enrollment = enroll(learner, cohort, f"enroll-{width}")["id"]
            courses = learner.call("/api/courses")["items"]
            assert len(courses) == 1 and courses[0]["published_revision_id"] == latest["id"]
            assert int(courses[0]["duration_seconds"]) == 900 and courses[0]["minimum_study_seconds"] == 600
            page = browser.new_page(viewport={"width": width, "height": 820})
            page.goto(origin)
            for label, value in (("学习空间代码", tenant), ("邮箱", f"{username}@example.test"), ("密码", password)):
                page.get_by_label(label).fill(value)

            def activate(label):
                page.get_by_role("button", name=label, exact=True).press("Enter")

            activate("登录")
            activate("课程")
            cards = page.locator(".course-card")
            expect(cards).to_have_count(1)
            expect(cards.first.get_by_role("heading", name=newer["title"])).to_be_visible()
            for text in ("v2 · operations-course", "适用学习空间 Harbor Institute", "课程时长 15 分钟 · 最低有效学时 10 分钟"):
                expect(cards.first.get_by_text(text, exact=True)).to_be_visible()
            cards.first.screenshot(path=evidence / f"course-card-{width}.png")

            for label in ("我的报名", "operations-exam", "考试与成绩", "开始考试"):
                activate(label)
            with page.expect_response(lambda res: res.url.endswith(f"/sittings/{sitting}/start") and res.request.method == "POST") as opened:
                activate("确认开考")
            assert opened.value.status == 201
            attempt_id = opened.value.json()["id"]
            path = f"/api/exams/attempts/{attempt_id}"
            toolbar = page.locator(".exam-toolbar")
            timer = toolbar.get_by_role("timer", name="剩余答题时间")
            status = toolbar.get_by_role("status")
            expect(timer).to_have_text(re.compile(r"剩余 \d+ 分 \d+ 秒"))
            expect(status).to_have_text("当前为服务器已保存的答卷。")
            before = timer.locator("strong").text_content()
            page.wait_for_function("previous => document.querySelector('.exam-toolbar strong')?.textContent !== previous", arg=before)
            answers = page.get_by_role("textbox", name="作答")
            expect(answers).to_have_count(5)
            answers.last.scroll_into_view_if_needed()
            assert toolbar.evaluate("el => { const r = el.getBoundingClientRect(); return r.top >= 0 && r.bottom <= innerHeight; }")
            answers.first.fill(expected_answer)
            expect(status).to_have_text("有修改尚未保存。")
            held = []

            def hold_save(route):
                held.append(route)

            page.route(f"**{path}/answers", hold_save)
            activate("保存进度")
            expect(status).to_have_text("正在保存答题进度。")
            if width == 390:
                assert len(held) == 1
                held.pop().abort()
                expect(status).to_have_text("保存失败，当前修改仍在本页。")
                expect(answers.first).to_have_value(expected_answer)
                toolbar.screenshot(path=evidence / "exam-save-failed-390.png")
                activate("保存进度")
                expect(status).to_have_text("正在保存答题进度。")
            assert len(held) == 1
            with page.expect_response(lambda res: res.url.endswith(path + "/answers") and res.request.method == "PUT") as saved:
                held.pop().continue_()
            assert saved.value.status == 200 and saved.value.json()["answer_version"] == 1
            expect(status).to_have_text("已保存答题进度。")
            toolbar.screenshot(path=evidence / f"exam-saved-{width}.png")
            activate("← 考试与成绩")
            activate("打开答卷")
            expect(answers.first).to_have_value(expected_answer)
            attempt = learner.call(path)
            assert attempt["answer_version"] == 1 and attempt["items"][0]["answer"] == expected_answer
            receipts.append({"viewport": width, "enrollment_id": enrollment, "attempt_id": attempt_id, "answer_version": attempt["answer_version"]})
            page.context.close()
        browser.close()
    (evidence / "catalog-exam.json").write_text(json.dumps({"course": courses[0], "attempts": receipts}, indent=2), encoding="utf-8")
    print("v3 catalog and exam: latest published revision, tenant scope, sticky countdown, interrupted save, retry and re-open passed.")


if __name__ == "__main__":
    run(sys.argv[1], Path(sys.argv[2]))
