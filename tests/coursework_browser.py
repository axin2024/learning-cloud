"""Check criterion evidence and resubmission history in the real coursework workspace."""

import json
from pathlib import Path
import secrets
import sys

from playwright.sync_api import expect, sync_playwright

from admission_http import Session, create_cohort, create_member, create_tenant, enroll, require_test_database
from coursework_http import utc_at
from enterprise_seats import publish


def run(origin, evidence_dir):
    require_test_database()
    tenant = "evidence-" + secrets.token_hex(5)
    password = secrets.token_hex(18)
    create_tenant(tenant, password)
    admin = Session(origin)
    admin.login(tenant, "admin@example.test", password)
    learner, _ = create_member(admin, origin, tenant, password, "student", ["learner"])
    _, marker_id = create_member(admin, origin, tenant, password, "marker", ["instructor"])
    course = publish(admin, "handover")
    cohort = create_cohort(admin, course, "evidence-cohort", 2)["id"]
    enrollment = enroll(learner, cohort, "coursework-evidence-enroll")["id"]
    base = "/api/coursework"
    admin.call(f"{base}/cohorts/{cohort}/staff/{marker_id}", "PUT", {"duty": "instructor"})
    assignment = admin.call(f"{base}/cohorts/{cohort}/assignments", "POST", {
        "title": "Handover controls", "instructions": "List the handover controls.",
        "due_at": utc_at(-1), "grace_minutes": 30, "required_for_completion": True, "pass_score": 60,
        "rubric": [{"label": "Observation", "points": 40}, {"label": "Control", "points": 60}],
    }, 201)
    admin.call(f"{base}/assignments/{assignment['id']}/publish", "POST", {"version": 1})
    work = f"{base}/enrollments/{enrollment}/assignments/{assignment['id']}"
    first = learner.call(work, "POST", {"answer": "Valve failed\nInspect the interlock\nRecord the inspection"}, 201, key="first")

    with sync_playwright() as driver:
        browser = driver.chromium.launch(channel="chrome", headless=True)
        errors = []

        def session(email):
            page = browser.new_page(viewport={"width": 390, "height": 820})
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.goto(origin)
            page.get_by_label("学习空间代码").fill(tenant)
            page.get_by_label("邮箱").fill(email + "@example.test")
            page.get_by_label("密码").fill(password)
            click(page, "登录")
            expect(page.get_by_role("button", name="退出", exact=True)).to_be_visible()
            return page

        def click(page, label):
            page.get_by_role("button", name=label, exact=True).click()

        marker = session("marker")
        for button in ("授课班期", "evidence-cohort", "Handover controls", "student", "批改第 1 版"):
            click(marker, button)
        dialog = marker.get_by_role("dialog")
        observation = dialog.get_by_role("group", name="Observation")
        observation.get_by_role("spinbutton", name="评分（满分 40）").fill("35")
        observation.get_by_role("spinbutton", name="证据起始行（可选）").fill("1")
        control = dialog.get_by_role("group", name="Control")
        control.get_by_role("spinbutton", name="评分（满分 60）").fill("30")
        control.get_by_label("评分项评语").fill("Add a schedule")
        control.get_by_role("spinbutton", name="证据起始行（可选）").fill("2")
        control.get_by_role("spinbutton", name="证据结束行（单行可留空）").fill("3")
        click(marker, "发布评分")
        expect(marker.get_by_text("65 / 100", exact=True)).to_be_visible()
        click(marker, "授权重交")
        dialog.get_by_label("重交要求").fill("Add an interval")
        click(marker, "确认授权")
        expect(marker.get_by_text("Add an interval", exact=True)).to_be_visible()

        student = session("student")
        for button in ("我的报名", "evidence-cohort", "作业与评分", "Handover controls", "提交新版本"):
            click(student, button)
        student.get_by_label("答卷正文").fill("Inspect every week\nLog sign-off")
        click(student, "确认交卷")
        version_one = student.locator("article.submission-card").filter(has=student.get_by_role("heading", name="第 1 版"))
        version_two = student.locator("article.submission-card").filter(has=student.get_by_role("heading", name="第 2 版"))
        expect(version_two.get_by_text("等待批改")).to_be_visible()
        evidence = version_one.get_by_role("row").filter(has_text="Control").get_by_role("button", name="查看第 2–3 行")
        for _ in range(50):
            if evidence.evaluate("button => button === document.activeElement"):
                break
            student.keyboard.press("Tab")
        else:
            raise AssertionError("The criterion evidence is not reachable by Tab")
        student.keyboard.press("Enter")
        expect(version_one.locator(".coursework-answer-line:focus")).to_have_text("2  Inspect the interlock")
        expect(version_one.locator(".evidence-line")).to_have_count(2)
        expect(version_two.locator(".evidence-line")).to_have_count(0)
        expect(version_one.get_by_text("重交授权已使用")).to_be_visible()
        assert not errors, errors
        history = learner.call(work)["items"]
        evidence_dir.mkdir(parents=True, exist_ok=True)
        student.screenshot(path=evidence_dir / "criterion-evidence-390.png", full_page=True)
        output = {"browser": browser.version, "viewport": 390, "original_submission": first["id"],
                  "revisions": [entry["revision"] for entry in history],
                  "marks": history[0]["rubric_marks"], "resubmission": history[0]["return_consumed_by"]}
        (evidence_dir / "criterion-evidence.json").write_text(json.dumps(output, indent=2), encoding="utf-8")
        print(json.dumps(output))
        browser.close()


if __name__ == "__main__":
    run(sys.argv[1], Path(sys.argv[2]))
