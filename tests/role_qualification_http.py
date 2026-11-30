"""Exercise the continuous qualification workflow using native courses, ballots and credentials."""

import base64
from datetime import datetime, timedelta, timezone
import json
from pathlib import Path
import secrets
import subprocess
import sys

from admission_http import PHP, Session, create_cohort, create_member, create_tenant, enroll, require_test_database
from coursework_http import utc_at
from enterprise_seats import company
from paths_reports_http import bind_cohort, complete, publish_course, test_exam
from practicum_http import excerpt


def assessed_case(admin, learner, learner_id, judges, cohort, rubric, revision):
    catalog = f"/api/competency/cohorts/{cohort}"
    key = f"q{revision}"
    admin.call(catalog + "/rubric", "PUT", {"rubric_id": rubric}, key=key)
    brief = {"title": "安全点检", "instructions": "提交点检过程。", "sample": "记录读数及复核结果。", "due_at": utc_at(90)}
    task = admin.call(catalog + "/practicums", "POST", brief, 201, key=key)["practicum_id"]
    task_url = f"/api/practicums/{task}"
    team = admin.call(task_url + "/teams", "POST", {"name": "现场演练", "members": [
        {"learner_id": learner_id, "responsibility": "点检", "material": "操作记录"},
    ]}, 201, key=f"{key}-team")
    team_url = f"{task_url}/teams/{team['team_id']}"
    learner.call(team_url + "/contribution", "PUT", {"previous_revision": 0, "body": "已按规程记录复核结果。"}, key=key)
    artifact = learner.call(team_url + "/artifacts", "POST", {
        "dimension_code": "inspect", "content_base64": base64.b64encode(b"Verification completed.").decode(),
        "anchor": {"page": 1},
    }, 201, key=key)
    submission = learner.call(task_url + "/submissions", "POST", {"team_id": team["team_id"], "attempt": 1,
                              "artifact_hashes": [artifact["digest"]], "rubric_rev": revision}, 201, key=key)
    prep = {"assignment_id": team["assignment_ids"][0], "excerpts": [excerpt(submission["evidence_manifest"]["artifacts"][0])]}
    cases = f"/api/practicum-reviews/submissions/{submission['submission_id']}/cases"
    case_id = admin.call(cases, "POST", prep, 201, key=key)["case_id"]
    case = f"/api/practicum-reviews/cases/{case_id}"
    for seat, (judge, judge_id) in zip(("first", "second"), judges):
        admin.call(case + "/seats", "PUT", {"seat": seat, "reviewer_id": judge_id}, key=f"{key}-{seat}")
        assert "learner_id" not in json.dumps(judge.call(case + "/ballot"))
        judge.call(case + "/ballot", "PUT", {"scores": [dict(code="inspect", score=85, reason="证据与量规相符")]}, key=key)
    assert learner.call(case + "/result")["meets_standard"]
    return case_id, case, submission["submission_id"]


def browser_readback(origin, tenant, password, evidence, path_id, q1, q2, effective_on):
    from playwright.sync_api import expect, sync_playwright

    with sync_playwright() as driver:
        browser = driver.chromium.launch(channel="chrome", headless=True)
        errors = []

        def login(name, width):
            page = browser.new_page(viewport={"width": width, "height": 860}, is_mobile=width <= 390, has_touch=width <= 390)
            page.set_default_timeout(8000)
            page.on("pageerror", lambda error: errors.append(str(error)))
            page.goto(origin)
            page.get_by_label("学习空间代码").fill(tenant)
            page.get_by_label("邮箱").fill(name + "@example.test")
            page.get_by_label("密码").fill(password)
            page.get_by_role("button", name="登录", exact=True).click()
            return page

        supervisor = login("training-supervisor", 1366)
        for name in ("企业购课", "plant-alpha", "持续岗位资格", "岗位策略预览"):
            supervisor.get_by_role("button", name=name, exact=True).click()
        for label, value in (("岗位代码", "operator"), ("上一策略版本", "1"), ("已发布学习路径编号", str(path_id)),
                             ("要求量规编号", str(q2)), ("过渡量规编号（逗号分隔）", str(q1)), ("批准生效日（UTC）", effective_on)):
            supervisor.get_by_label(label, exact=True).fill(value)
        assert supervisor.locator(f"#qualification-paths option[value='{path_id}']").text_content() == "Inspection path"
        supervisor.get_by_role("button", name="查看人员与任务预览", exact=True).click()
        expect(supervisor.get_by_role("heading", name="批准前预览", exact=True)).to_be_visible()
        expect(supervisor.get_by_role("row").filter(has_text="operator-beta")).to_contain_text("需要")
        for name in ("← 持续岗位资格", "团队资格一览", "operator-alpha"):
            supervisor.get_by_role("button", name=name, exact=True).click()
        expect(supervisor.get_by_text("评审 #", exact=False)).to_be_visible()
        expect(supervisor.get_by_text("当前要求版本", exact=True)).to_be_visible()
        supervisor.screenshot(path=evidence / "qualification-supervisor-1366.png", full_page=True)
        learner = login("operator-beta", 390)
        learner.get_by_role("button", name="我的岗位资格", exact=True).click()
        expect(learner.get_by_role("button", name="打开必修学习路径")).to_be_visible()
        expect(learner.get_by_role("row").filter(has_text="必修路径").first).to_be_visible()
        assert learner.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        learner.screenshot(path=evidence / "qualification-learner-390.png", full_page=True)
        assert not errors, errors
        browser.close()


def run(origin, evidence=None):
    require_test_database()
    tenant = "role-qualification-" + secrets.token_hex(4)
    password = secrets.token_hex(16)
    ids = create_tenant(tenant, password)
    admin = Session(origin)
    admin.login(tenant, "admin@example.test", password)
    alpha, alpha_id = create_member(admin, origin, tenant, password, "operator-alpha", ["learner"])
    beta, beta_id = create_member(admin, origin, tenant, password, "operator-beta", ["learner"])
    manager, manager_id = create_member(admin, origin, tenant, password, "training-supervisor", ["learner"])
    other, other_id = create_member(admin, origin, tenant, password, "alternate-supervisor", ["learner"])
    judges = [create_member(admin, origin, tenant, password, "reviewer-" + i, ["instructor"]) for i in ("one", "two")]
    company_id = company(admin, "plant-alpha")
    employer = f"/api/companies/{company_id}"
    rival = f"/api/companies/{company(admin, 'plant-beta')}"
    for url, client, uid, nickname in ((employer, manager, manager_id, "training-supervisor"), (rival, other, other_id, "alternate-supervisor")):
        admin.call(f"{url}/administrators/{uid}", "PUT", {"enabled": True})
        client.login(tenant, f"{nickname}@example.test", password)
    department = admin.call(employer + "/departments", "POST", dict(code="inspection", name="Inspection"), 201)["id"]
    admin.call(employer + "/learners", "POST", {"department_id": department, "learner_ids": [alpha_id, beta_id]})
    root = employer + "/qualifications"

    def fixed(action, time, **args):
        result = subprocess.run([*PHP, "tests/qualification_clock.php"], capture_output=True, text=True, encoding="utf-8", timeout=20,
                                input=json.dumps(dict(action=action, at=time.isoformat(), tenant=ids["tenant_id"],
                                                      account=ids["account_id"], company=company_id, **args)))
        assert result.returncode == 0, result.stderr
        return json.loads(result.stdout)

    now = datetime.now(timezone.utc)
    past = now.replace(hour=12, minute=0, second=0, microsecond=0) - timedelta(days=2)
    today = now.date().isoformat()
    tomorrow = (now.date() + timedelta(days=1)).isoformat()
    resume = publish_course(admin, "foundation")
    workshop = publish_course(admin, "workshop")
    catalog = "/api/learning-paths"
    path = admin.call(catalog, "POST", {"code": "inspection-path", "title": "Inspection path", "description": "Practice after foundation",
                                        "course_ids": [resume, workshop]}, 201)
    steps = admin.call(f"{catalog}/{path['id']}/publish", "POST", {"version": 1})["steps"]
    old_cohort = create_cohort(admin, workshop, "q1-assessment", 5)["id"]
    enroll(alpha, old_cohort, "q1-assessment")
    rubric = dict(code="operator", title="设备点检资格", level="员工", previous_revision=0, passing_score=60, arbitration_gap=15,
                  dimensions=[dict(code="inspect", name="点检", parent_code=None, weight_pct=100, minimum_score=60, mandatory=True,
                                   evidence_kind="document", evidence_scope="personal", evidence_requirement="标明点检记录页码")])
    q1, q2 = [admin.call("/api/competency/rubrics", "POST", dict(rubric, previous_revision=r), 201, key=f"version-{r}")["rubric_id"] for r in (0, 1)]
    old_case, _, _ = assessed_case(admin, alpha, alpha_id, judges, old_cohort, q1, 1)
    q1_card = fixed("issue", past - timedelta(days=30), case=old_case)
    first_day = past - timedelta(days=30)
    proposal = dict(role_code="operator", path_id=path["id"], rubric_id=q2, transition_rubrics=[q1], training_days=20,
                    lead_days=30, previous_revision=0, effective_on=first_day.date().isoformat())

    events = [dict(event_key=key, learner_id=uid, department_id=department, role_code="operator", source_version=2,
                   effective_on=proposal["effective_on"], evidence_ref=f"hr/import/{key}") for key, uid in (("hr-alpha", alpha_id), ("hr-beta", beta_id))]
    body = {"events": events}
    receipt = manager.call(root + "/events", "POST", body, 201, key="import-1")
    replay = manager.call(root + "/events", "POST", body, 201, key="import-2")
    assert all(row["replayed"] and row["id"] == original["id"] for row, original in zip(replay["items"], receipt["items"]))
    assert manager.call(root + "/events", "POST", {"events": [dict(events[0], evidence_ref="changed")]}, 409, key="import-conflict")["error"] == "qualification_event_conflict"
    assert fixed("policy", first_day, policy=proposal)["revision"] == 1
    beta_view = beta.call("/api/me/role-qualifications")
    assert len(beta_view["items"][0]["steps"]) == 2 and len(beta_view["items"][0]["tasks"]) == 1
    assert beta_view["items"][0]["tasks"][0]["kind"] == "initial"
    first_team = fixed("team", first_day)["items"]
    assert [(r["source_version"], r["policy"]["revision"], r["status"], r["reason"]) for r in first_team] == [
        (2, 1, "expiring", "accepted_transition"), (2, 1, "missing", "no_accepted_credential"),
    ]
    preview = manager.call(root + "/preview", "POST", dict(proposal, previous_revision=1, effective_on=tomorrow))
    assert len(preview["items"]) == 2 and all(item["task_needed"] for item in preview["items"])

    # The credential expires exactly at noon UTC. Repeated scans retain its cycle on both sides of that instant.
    for time in (first_day, first_day, past - timedelta(seconds=1), past, past + timedelta(seconds=1)):
        assert fixed("scan", time)["opened"] == 0
    assert fixed("team", past)["items"][0]["reason"] == "expired"
    expired_tasks = alpha.call("/api/me/role-qualifications")["task_history"]
    assert len(expired_tasks) == 1 and expired_tasks[0]["prior_credential_id"] == q1_card["credential_id"]
    public = Session(origin)
    assert public.call("/api/verify-credential/" + q1_card["serial"]) == {"status": "expired", "date": past.date().isoformat()}

    prerequisite = bind_cohort(admin, resume, steps[0]["id"], "foundation-training")["id"]
    advanced = bind_cohort(admin, workshop, steps[1]["id"], "q2-assessment")["id"]
    e1 = enroll(alpha, prerequisite, "q2-foundation")["id"]
    complete(admin, alpha, e1, test_exam(admin, resume, prerequisite, now))
    e2 = enroll(alpha, advanced, "q2-enrollment")["id"]
    _, q2_case, q2_submission = assessed_case(admin, alpha, alpha_id, judges, advanced, q2, 2)
    complete(admin, alpha, e2, test_exam(admin, workshop, advanced, now))
    assert [step["completed"] for step in alpha.call("/api/me/role-qualifications")["items"][0]["steps"]] == [1, 1]
    assert manager.call(root + f"/team?learner_id={alpha_id}")["items"][0]["status"] == "missing"
    minted = admin.call(q2_case + "/credential", "POST", {"valid_days": 365}, 201, key="q2-issue")
    assert admin.call(q2_case + "/credential", "POST", {"valid_days": 365}, 201, key="q2-issue-retry") == minted
    current = manager.call(root + f"/team?learner_id={alpha_id}")["items"][0]
    assert current["status"] == "valid" and current["credential"]["rubric_revision"] == 2
    assert current["credential"]["issued_at"] and current["credential"]["submission_id"] == q2_submission
    history = manager.call(root + f"/team?learner_id={alpha_id}&on={proposal['effective_on']}")["items"][0]
    assert history["credential"]["id"] == q1_card["credential_id"] and history["status"] == "expiring"
    assert manager.call(root + "/scan", "POST")["completed"] == 1
    if evidence:
        browser_readback(origin, tenant, password, evidence, path["id"], q1, q2, tomorrow)

    older = dict(events[0], event_key="hr-late", source_version=1, evidence_ref="hr/archive/original")
    rejected = manager.call(root + "/events", "POST", {"events": [older]}, 201, key="older")["items"][0]
    assert rejected["disposition"] == "review" and rejected["review_reason"] == "older_source_version"
    assert manager.call(root + "/review")["items"][0]["evidence_ref"] == older["evidence_ref"]
    assert manager.call(root + f"/team?learner_id={alpha_id}")["items"][0]["source_version"] == 2
    revoke = admin.call(q2_case + "/revoke", "POST", {"credential_id": minted["credential_id"], "reason": "复核撤回"}, key="q2-revoke")
    assert revoke["status"] == "revoked"
    assert manager.call(root + f"/team?learner_id={alpha_id}")["items"][0]["reason"] == "revoked"
    assert public.call("/api/verify-credential/" + minted["serial"]) == {"status": "revoked", "date": today}
    def scheduled_scan():
        output = subprocess.run([*PHP, "bin/learning.php", "qualification-sweep"], capture_output=True,
                                text=True, encoding="utf-8", timeout=20, check=True)
        return json.loads(output.stdout)

    assert scheduled_scan()["opened"] == 1
    assert scheduled_scan()["opened"] == 0

    exemption = dict(learner_id=beta_id, starts_on=today, ends_before=tomorrow, reason="短期过渡批准", evidence_ref="approval/42")
    manager.call(root + "/exemptions", "POST", exemption, 201, key="temporary")
    assert manager.call(root + "/exemptions", "POST", exemption, 409, key="temporary-overlap")["error"] == "qualification_exemption_overlaps"
    excused = manager.call(root + f"/team?learner_id={beta_id}")["items"][0]
    assert excused["status"] == "exempt" and excused["exemption"]["approved_by"] == manager_id
    assert beta.call("/api/me/role-qualifications")["items"][0]["tasks"] == []
    ended = fixed("team", datetime.fromisoformat(tomorrow).replace(tzinfo=timezone.utc))["items"][1]
    assert ended["status"] == "missing" and ended["exemption"] is None
    assert other.call(root + f"/team?learner_id={beta_id}", status=404)["error"] == "company_not_found"
    assert other.call(rival + f"/qualifications/team?learner_id={beta_id}", status=404)["error"] == "qualification_assignment_not_found"
    departure = dict(events[1], event_key="hr-exit", source_version=3, effective_on=today, role_code=None)
    manager.call(root + "/events", "POST", {"events": [departure]}, 201, key="exit")
    assert beta.call("/api/me/role-qualifications")["task_history"][0]["state"] == "closed"
    assert beta.call("/api/me/role-qualifications")["items"] == []
    if evidence:
        (evidence / "qualifications.json").write_text(json.dumps(dict(replay=replay, preview=preview, q1=history, q2=current,
            expired_cycle=expired_tasks[0], old_event=rejected, exemption=excused, ended=ended, revoked=revoke), ensure_ascii=False, indent=2), encoding="utf-8")
    print("LRN-01–05: stable imports, fixed-clock renewal, native Q2 issuance, historical Q1, scheduled recovery, exemptions and company scope.")


if __name__ == "__main__":
    run(sys.argv[1], Path(sys.argv[2]) if len(sys.argv) > 2 else None)
