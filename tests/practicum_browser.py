import json
import os
from pathlib import Path
import re
import subprocess
import sys
import cv2
import numpy as np
from playwright.sync_api import expect, sync_playwright


from credentials_http import run as run_credentials
from admission_http import Session, create_member, enroll
from practicum_http import run

origin = sys.argv[1]
evidence_output = Path(sys.argv[2]) if len(sys.argv) > 2 else None


def tab_to(page, target):
    expect(target).to_be_visible()
    for _ in range(120):
        if target.evaluate("element => element === document.activeElement"):
            return
        page.keyboard.press("Tab")
    raise AssertionError(f"Cannot reach {target} by Tab")


def enter(page, target):
    tab_to(page, target)
    page.keyboard.press("Enter")


def capture(page, label):
    if evidence_output:
        page.screenshot(path=evidence_output.with_name(f"{label}-{page.viewport_size['width']}.png"), full_page=True)


def department_checkpoint(space, secret, phase):
    with sync_playwright() as driver:
        browser = driver.chromium.launch(channel="chrome",headless=True)
        page = browser.new_page()
        page.goto(origin)
        page.get_by_label("学习空间代码").fill(space)
        page.get_by_label("邮箱").fill("training-manager@example.test")
        page.get_by_label("密码").fill(secret)
        def click(name):
            page.get_by_role("button",name=name,exact=True).click()
        click("登录")
        click("企业购课")
        click("training-plant")
        click("岗位能力盘点")
        click("点检车间")
        page.get_by_role("heading",name="实训技术员").wait_for()
        row = page.get_by_role("row").filter(has_text="inspector")
        row.get_by_text({"awaiting_evidence":"待认证","under_appeal":"申诉中","qualified":"达标"}[phase],exact=True).wait_for()
        assert row.get_by_text("80.0" if phase=="qualified" else "72.5",exact=True).count() >= 1
        print("Department browser",phase,row.inner_text().replace("\n"," "),flush=True)
        browser.close()
tenant, password, appeal = run(origin, department_checkpoint, evidence_output)
public_cards = run_credentials(origin)
with sync_playwright() as playwright:
    browser = playwright.chromium.launch(channel="chrome", headless=True)
    errors = []
    def session(email, width=1440, keyboard=False):
        page = browser.new_page(viewport={"width": width, "height": 900 if width > 400 else 820})
        page.set_default_timeout(7000)
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.goto(origin)
        for label, value in [("学习空间代码", tenant), ("邮箱", email + "@example.test"), ("密码", password)]:
            field = page.get_by_label(label)
            if keyboard:
                tab_to(page, field)
                page.keyboard.type(value)
            else:
                field.fill(value)
        activate(page, "登录", keyboard)
        page.get_by_role("button", name="退出", exact=True).wait_for()
        return page
    def activate(page, name, keyboard=False):
        control = page.get_by_role("button", name=name, exact=True)
        if keyboard:
            enter(page, control)
        else:
            control.click()

    click = activate

    admin_api = Session(origin)
    admin_api.login(tenant, "admin@example.test", password)
    courses = admin_api.call("/api/courses")["items"]
    workshop = next(course["id"] for course in courses if course["slug"] == "workshop")
    spring = next(cohort["id"] for cohort in admin_api.call("/api/cohorts")["items"] if cohort["name"] == "spring")
    cohort_id = admin_api.call("/api/cohorts", "POST", {
        "course_id": workshop, "code": "browser-freeze", "name": "browser-freeze", "capacity": 10,
        "registration_open": False, "starts_on": "2030-01-01", "ends_on": "2030-01-15",
    }, 201)["id"]
    versions = admin_api.call("/api/competency/rubrics")["items"]
    expected_rubric = admin_api.call(f"/api/competency/rubrics/{versions[-1]['id']}")
    certification = session("admin", 390, keyboard=True)
    for step in ("班期", "browser-freeze", "岗位实训", "选择并冻结评分标准"):
        activate(certification, step, keyboard=True)
    freeze = certification.get_by_role("dialog", name="冻结本班评分标准")
    expect(freeze.get_by_text("关联班期 browser-freeze。冻结后此班继续使用该版本。", exact=True)).to_be_visible()
    expect(freeze.get_by_role("heading", name="实训技术员 · 初级 · v1", exact=True)).to_be_visible()
    picker = freeze.get_by_label("岗位标准版本")
    tab_to(certification, picker)
    certification.keyboard.press("ArrowDown")
    expect(freeze.get_by_role("heading", name="实训技术员 · 初级 · v2", exact=True)).to_be_visible()
    expect(freeze.get_by_text("加权通过线 60 / 100 分 · 仲裁分差 15 分", exact=True)).to_be_visible()
    group = freeze.locator(".rubric-group").filter(has=certification.get_by_role("heading", name="交付", exact=True))
    expect(group.locator("summary")).to_have_count(5)
    for name in ("核验", "质量"):
        summary = group.locator("summary").filter(has_text=f"{name} · 20%")
        enter(certification, summary)
        expect(summary.locator("..").get_by_text("评分锚点 60 / 100 分", exact=True)).to_be_visible()
    expect(group.get_by_text("低于此分数须补训。", exact=True).filter(visible=True)).to_have_count(1)
    capture(certification, "rubric-before-freeze")
    lock_url = f"/api/competency/cohorts/{cohort_id}/rubric"
    with certification.expect_response(lambda response: response.url.endswith(lock_url) and response.request.method == "PUT") as frozen:
        activate(certification, "冻结此版本", keyboard=True)
    assert frozen.value.ok
    rubric_receipt = frozen.value.json()
    assert rubric_receipt["cohort_id"] == cohort_id and rubric_receipt["rubric_rev"] == 2
    assert rubric_receipt["required_dimensions"] == ["delivery", "plan", "check"]
    assert rubric_receipt["rubric_id"] == expected_rubric["rubric_id"]
    assert admin_api.call(lock_url) == rubric_receipt
    expect(certification.get_by_role("heading", name="实训技术员 · 初级 · v2", exact=True)).to_be_visible()
    assert admin_api.call(f"/api/competency/cohorts/{spring}/rubric")["rubric_rev"] == 1
    certification.close()

    def member_task(page, keyboard=False):
        for label in ("班期", "spring", "岗位实训", "产线设备点检"):
            activate(page, label, keyboard)

    def delivery_link(page, attempt):
        return page.get_by_role("row").filter(has=page.locator("td:nth-child(2)").filter(has_text=re.compile(f"^{attempt}$"))).get_by_role(
            "button", name="查看证据与差异")

    def upload_and_deliver(page, attempt, content):
        activate(page, "上传证据", keyboard=True)
        dialog = page.get_by_role("dialog")
        dimensions = page.get_by_label("证据维度")
        tab_to(page, dimensions)
        codes = dimensions.locator("option").evaluate_all("options => options.map(option => option.value)")
        page.keyboard.press("Home")
        for _ in range(codes.index("check")):
            page.keyboard.press("ArrowDown")
        expect(dimensions).to_have_value("check")
        filename = f"inspection-v{attempt}.txt"
        file_input = page.get_by_label("作品文件", exact=False)
        with page.expect_file_chooser() as chooser:
            enter(page, file_input)
        chooser.value.set_files({"name": "oversize.txt", "mimeType": "text/plain", "buffer": b"x" * 2097153})
        activate(page, "保存", keyboard=True)
        expect(dialog.get_by_role("status")).to_have_text("oversize.txt · 上传失败")
        expect(dialog.get_by_role("alert")).to_contain_text("最大 2 MiB")

        file_input.set_input_files({"name": filename, "mimeType": "text/plain", "buffer": content})
        expect(dialog.get_by_role("status")).to_have_text(f"{filename} · 待上传")
        first = {}
        pattern = "**/artifacts"

        def lose_response(route):
            assert route.request.method == "POST"
            remote = route.fetch()
            assert remote.status == 201, remote.text()
            first.update(receipt=remote.json(), url=route.request.url, key=route.request.headers["idempotency-key"])
            route.abort("failed")

        page.route(pattern, lose_response, times=1)
        activate(page, "保存", keyboard=True)
        expect(dialog.get_by_role("status")).to_have_text(f"{filename} · 上传失败")
        expect(dialog.get_by_role("alert")).to_have_text("暂时无法连接服务器，请重试。")
        capture(page, "learner-upload-failed")
        expect(file_input).to_be_enabled()
        progress = dialog.get_by_role("progressbar", name="文件上传进度")
        network = page.context.new_cdp_session(page)
        network.send("Network.enable")
        network.send("Network.emulateNetworkConditions", {"offline": False, "latency": 30, "downloadThroughput": -1, "uploadThroughput": 160000})
        try:
            with page.expect_response(lambda r: r.url == first["url"] and r.request.method == "POST") as upload:
                activate(page, "保存", keyboard=True)
                expect(progress).to_be_visible()
                page.wait_for_function("() => { const meter = document.querySelector('.practicum-upload-progress'); return !meter.hidden && meter.value > 0 && meter.value < 100; }")
                capture(page, "learner-upload-progress")
        finally:
            network.send("Network.emulateNetworkConditions", {"offline": False, "latency": 0, "downloadThroughput": -1, "uploadThroughput": -1})
            network.detach()
        assert upload.value.status == 201, upload.value.text()
        assert upload.value.request.headers["idempotency-key"] == first["key"]
        artifact = upload.value.json()
        assert artifact == first["receipt"]
        digest = artifact["digest"]
        drafts = page.request.get(first["url"]).json()["items"]
        assert [draft["artifact_id"] for draft in drafts if draft["digest"] == digest] == [artifact["artifact_id"]]
        expect(page.get_by_text(f"{filename} · 已接收，证据 #{artifact['artifact_id']}", exact=True)).to_be_visible()
        activate(page, "提交小组作品", keyboard=True)
        expect(dialog.get_by_text(f"冻结第 {attempt} 次交付", exact=True)).to_be_visible()
        expect(dialog.get_by_text(f"作品第 {attempt} 版 · 量规 v1", exact=True)).to_be_visible()
        expect(dialog.get_by_text(f"证据 #{artifact['artifact_id']} · 原件第 1 页", exact=True)).to_be_visible()
        capture(page, "learner-upload-preview")
        with page.expect_response(lambda r: r.url.endswith("/submissions") and r.request.method == "POST") as finished:
            activate(page, "保存", keyboard=True)
        assert finished.value.status == 201, finished.value.text()
        result = finished.value.json()
        assert result["attempt"] == attempt
        assert digest in [artifact["digest"] for artifact in result["evidence_manifest"]["artifacts"]]
        return result

    for width in (1440, 390):
        learner = session("learner", width)
        member_task(learner)
        delivery_link(learner, 2).click()
        click(learner, "评审与定分")
        click(learner, "查看评审")
        click(learner, "凭证与申诉")
        dispute = learner.get_by_role("row").filter(has=learner.get_by_role("cell", name=str(appeal["appeal_id"]), exact=True))
        expect(dispute.get_by_role("cell", name="已改判")).to_be_visible()
        dispute.get_by_role("button", name="查看申诉").click()
        expect(learner.get_by_role("heading", name=f"申诉 #{appeal['appeal_id']}")).to_be_visible()
        expect(learner.get_by_role("heading", name="申诉证据 · 第 2 次交付")).to_be_visible()
        expect(learner.get_by_text(f"交付编号 #{appeal['submission_id']} ·", exact=False)).to_be_visible()
        ruling = learner.get_by_role("heading", name="复核裁定").locator("xpath=..")
        expect(ruling.get_by_role("cell", name=appeal["reason"], exact=True)).to_be_visible()
        expect(ruling.get_by_role("cell", name=re.compile(r"^55(?:\.0+)?$"))).to_be_visible()
        expect(ruling.get_by_role("cell", name=re.compile(r"^80(?:\.0+)?$"))).to_be_visible()
        for label, serial in [("v1", appeal["original_serial"]), ("v2", appeal["replacement_serial"])]:
            expect(ruling.get_by_role("link", name=f"{label} · {serial}")).to_have_attribute("href", f"/verify?serial={serial}")
        capture(learner, "learner-appeal")
        learner.context.close()
        public = browser.new_page(viewport={"width": width, "height": 820})
        for state, serial in public_cards.items():
            public.goto(f"{origin}/verify?serial={serial}")
            result = public.locator("#verification-result")
            expect(result.get_by_role("heading", name={"expired": "证书已到期", "revoked": "证书已撤销"}[state])).to_be_visible()
            expect(result.get_by_text(serial, exact=True)).to_be_visible()
            expect(result.get_by_role("heading", name="证书有效")).to_have_count(0)
            assert public.evaluate("document.documentElement.scrollWidth === window.innerWidth")
            assert not public.context.cookies()
            capture(public, "public-credential-" + state)
        public.context.close()

    pupil = session("inspector", 390, keyboard=True)
    pupil.get_by_role("heading", name="我的报名").wait_for()
    pupil.get_by_text("当前作品第 3 版", exact=False).wait_for()
    pupil.get_by_text("任务截止", exact=False).wait_for()
    start = pupil.get_by_role("button", name="开始学习", exact=True)
    enter(pupil, start)
    reading = pupil.get_by_role("heading", name="Reading", exact=True)
    expect(reading).to_be_focused()
    pupil.keyboard.press("Tab")
    expect(pupil.get_by_role("button", name="开始阅读计时")).to_be_focused()
    pupil.keyboard.press("Enter")
    expect(pupil.locator(".material strong")).not_to_have_text("0 秒 / 10 分 0 秒")
    with pupil.expect_response(lambda r: "/intervals" in r.url and r.request.method == "POST") as checkpoint:
        pupil.keyboard.press("Enter")
    assert checkpoint.value.status == 201, checkpoint.value.text()
    assert checkpoint.value.request.post_data_json["end_second"] > 0
    saved_progress = pupil.locator(".material strong").inner_text()
    activate(pupil, "我的报名", keyboard=True)
    resume = pupil.get_by_role("button", name="继续学习", exact=True)
    expect(resume).to_be_visible()
    assert pupil.evaluate("document.documentElement.scrollWidth === window.innerWidth")
    enter(pupil, resume)
    expect(reading).to_be_focused()
    expect(pupil.locator(".material strong")).to_have_text(saved_progress)
    capture(pupil, "learner-resume")
    pupil.set_viewport_size({"width": 1440, "height": 940})
    pupil.reload()
    enter(pupil, resume)
    expect(reading).to_be_focused()
    expect(pupil.locator(".material strong")).to_have_text(saved_progress)
    capture(pupil, "learner-resume")
    pupil.set_viewport_size({"width": 320, "height": 760})
    click(pupil, "班期")
    click(pupil, "日历")
    expect(pupil.get_by_role("button", name="日历", exact=True)).to_have_attribute("aria-pressed", "true")
    pupil.get_by_label("班期月份").fill("2026-12")
    date = pupil.get_by_role("button", name="2026-12-15 · 2 个班期", exact=True)
    date.focus()
    pupil.keyboard.press("Enter")
    expect(date).to_be_focused()
    expect(pupil.get_by_role("button", name="spring", exact=True)).to_be_visible()
    assert pupil.evaluate("document.documentElement.scrollWidth === window.innerWidth")
    click(pupil, "列表")
    expect(pupil.get_by_role("button", name="spring", exact=True)).to_be_visible()
    pupil.set_viewport_size({"width": 1440, "height": 940})
    member_task(pupil, keyboard=True)
    pupil.get_by_text("内部材料-核查", exact=True).wait_for()
    assert pupil.get_by_text("内部材料-组长", exact=True).count() == 0
    click(pupil, "记录个人贡献")
    pupil.get_by_role("dialog").get_by_label("核查").fill("追加复查传感器读数")
    click(pupil, "保存")
    pupil.get_by_text("追加复查传感器读数", exact=True).wait_for()
    click(pupil, "申请补交")
    pupil.get_by_label("补交原因").fill("追加独立复查")
    click(pupil, "保存")
    pupil.get_by_text("待审批", exact=True).wait_for()
    mentor = session("mentor")
    click(mentor, "授课班期")
    click(mentor, "岗位实训")
    click(mentor, "产线设备点检")
    mentor.get_by_text("内部材料-组长", exact=True).wait_for()
    click(mentor, "批准补交")
    mentor.get_by_label("补交截止时刻（UTC）").fill("2030-01-01T12:00")
    click(mentor, "保存")
    mentor.get_by_text("2030-01-01 12:00:00 UTC", exact=True).wait_for()
    fourth = upload_and_deliver(pupil, 4, b"independent inspection\n" * 30000)
    enter(pupil, delivery_link(pupil, 4))
    pupil.get_by_role("heading", name="第 4 次交付").wait_for()
    pupil.get_by_text("必交证据齐全。", exact=True).wait_for()
    click(pupil, "我的报名")
    pupil.get_by_text("当前作品第 4 版", exact=False).wait_for()
    admin = session("admin")
    member_task(admin)
    admin.get_by_role("button", name="查看证据与差异").first.click()
    click(admin, "评审与定分")
    admin.get_by_role("button", name="查看评审", exact=True).first.click()
    admin.get_by_text("加权分 78.5 · 达标", exact=True).wait_for()
    click(admin, "凭证与申诉")
    qr_image = admin.locator("canvas").screenshot()
    decoded, _, _ = cv2.QRCodeDetector().detectAndDecode(cv2.imdecode(np.frombuffer(qr_image, np.uint8), cv2.IMREAD_GRAYSCALE))
    assert decoded == admin.get_by_role("link", name="打开公开查验页").get_attribute("href")
    anonymous = browser.new_page()
    anonymous.set_viewport_size({"width": 320, "height": 700})
    anonymous.goto(decoded)
    anonymous.get_by_role("heading", name="证书已撤销").wait_for()
    assert anonymous.locator("#verification-result dt").all_text_contents() == ["证书编号", "失效日期"]
    assert anonymous.evaluate("document.documentElement.scrollWidth === window.innerWidth")
    judge = session("judge-three")
    click(judge, "匿名评审")
    judge.get_by_role("row").filter(has_text="裁决评委").get_by_role("button").click()
    judge.get_by_text("依据复测结果裁定", exact=True).wait_for()
    assert judge.get_by_text("内部材料-组长", exact=True).count() == 0
    admin.reload()
    member_task(admin)
    admin.get_by_role("button", name="查看证据与差异").nth(3).click()
    click(admin, "评审与定分")
    admin.get_by_role("button", name="制备匿名件").first.click()
    for control in admin.locator("textarea[name=excerpt]").all():
        control.fill("已核对匿名作品和原件")
    image_ok, png = cv2.imencode(".png", np.full((16,32,3), (30,100,180), np.uint8))
    assert image_ok
    admin.locator("input[accept='image/*']").set_input_files({"name":"sanitized.png","mimeType":"image/png","buffer":png.tobytes()})
    admin.locator("input[accept='video/*']").set_input_files(str(Path(__file__).resolve().parent / "fixtures/gauge-inspection.webm"))
    with admin.expect_response(lambda r:"/cases" in r.url and r.request.method=="POST") as created:
        click(admin, "保存")
    assert created.value.status==201, created.value.text()
    case_id=created.value.json()["case_id"]
    first_judge=session("judge-one")
    reviewer=first_judge.evaluate("async () => (await api('/api/session')).actor.account_id")
    seat = admin.evaluate("async ([c,r]) => api('/api/practicum-reviews/cases/'+c+'/seats','PUT',{seat:'first',reviewer_id:r},crypto.randomUUID())",[case_id,reviewer])
    first_judge.set_viewport_size({"width": 1440, "height": 900})
    click(first_judge, "匿名评审")
    click(first_judge, f"#{seat['review_id']}")
    first_judge.get_by_text("作品第 4 版", exact=False).wait_for()
    evidence = first_judge.get_by_role("heading", name="作品与证据")
    rubric = first_judge.get_by_role("heading", name="评分量规")
    assert evidence.bounding_box()["x"] < rubric.bounding_box()["x"]
    screen=first_judge.get_by_label("匿名证据图片")
    first_judge.wait_for_function("() => document.querySelector('canvas[aria-label=匿名证据图片]')?.getContext('2d').getImageData(0,0,1,1).data[0] === 180")
    assert screen.evaluate("c => c.width===32 && c.height===16")
    clip=first_judge.get_by_label("匿名证据视频画面")
    click(first_judge, "播放片段")
    first_judge.wait_for_function("() => Number(document.querySelector('input[aria-label=查看证据视频各帧]')?.value)>0")
    assert clip.evaluate("c => c.width===96 && c.height===64")
    for width in (390, 320):
        first_judge.set_viewport_size({"width": width, "height": 820})
        expect(rubric).to_be_visible()
        expect(evidence).to_be_hidden()
        assert first_judge.evaluate("document.documentElement.scrollWidth === window.innerWidth")
    plan = first_judge.get_by_role("group", name="计划", exact=True)
    reason = plan.get_by_label("评分理由")
    reason.fill("匿名画面与量规位置一致。")
    plan.get_by_label("得分（0–100）").fill("81")
    plan.get_by_role("button", name="定位计划证据 1").click()
    target = first_judge.get_by_role("heading", name="计划 · 证据 1")
    expect(target).to_be_focused()
    expect(rubric).to_be_hidden()
    expect(first_judge.get_by_text("原图左 0%，上 0%", exact=False)).to_be_visible()
    click(first_judge, "返回评分")
    expect(reason).to_have_value("匿名画面与量规位置一致。")
    expect(plan.get_by_label("得分（0–100）")).to_have_value("81")
    expect(first_judge.get_by_text("已填写 1 / 4 项")).to_be_visible()
    for name in ("交付", "核验", "记录"):
        group = first_judge.get_by_role("group", name=name, exact=True)
        group.get_by_label("得分（0–100）").fill("80")
        group.get_by_label("评分理由").fill("已定位证据并逐项核对。")
    assert "内部材料-组长" not in first_judge.locator("#content").inner_text()
    click(first_judge, "核对评分")
    expect(first_judge.get_by_role("dialog").get_by_text("81", exact=True)).to_be_visible()
    with first_judge.expect_response(lambda r: "/ballot" in r.url and r.request.method == "PUT") as locked:
        click(first_judge, "锁定评分")
    assert locked.value.status == 200 and locked.value.json()["scores"]["plan"]["score"] == 81
    expect(first_judge.get_by_text("已锁定", exact=False)).to_be_visible()
    expect(first_judge.get_by_text("81 / 100", exact=True)).to_be_visible()
    expect(first_judge.get_by_text("匿名画面与量规位置一致。", exact=True)).to_be_visible()
    if len(sys.argv) > 2:
        first_judge.screenshot(path=str(Path(sys.argv[2]).with_name("v3-review-320.png")), full_page=True)
    pupil.set_viewport_size({"width": 390, "height": 820})
    member_task(pupil, keyboard=True)
    activate(pupil, "申请补交", keyboard=True)
    tab_to(pupil, pupil.get_by_label("补交原因"))
    pupil.keyboard.insert_text("第二份复核作品")
    activate(pupil, "保存", keyboard=True)
    mentor.reload()
    click(mentor, "授课班期")
    click(mentor, "岗位实训")
    click(mentor, "产线设备点检")
    click(mentor, "批准补交")
    mentor.get_by_label("补交截止时刻（UTC）").fill("2030-01-01T12:00")
    click(mentor, "保存")
    expect(mentor.get_by_role("row").filter(has_text="第二份复核作品")).to_contain_text("2030-01-01 12:00:00 UTC")
    fifth = upload_and_deliver(pupil, 5, b"independent inspection with a second sensor\n" * 16000)
    assert fourth["submission_id"] != fifth["submission_id"] and fourth["manifest_digest"] != fifth["manifest_digest"]
    for width in (390, 1440):
        pupil.set_viewport_size({"width": width, "height": 820})
        for receipt in (fourth, fifth):
            attempt = receipt["attempt"]
            enter(pupil, delivery_link(pupil, attempt))
            expect(pupil.get_by_role("heading", name=f"第 {attempt} 次交付")).to_be_visible()
            expect(pupil.get_by_text(f"清单摘要 {receipt['manifest_digest']}", exact=True)).to_be_visible()
            capture(pupil, f"learner-delivery-{attempt}")
            enter(pupil, pupil.get_by_role("button", name="← 产线设备点检", exact=True))
    admin = Session(origin)
    admin.login(tenant, "admin@example.test", password)
    cohort_id = next(item["id"] for item in admin.call("/api/cohorts")["items"] if item["name"] == "spring")
    trainee, _ = create_member(admin, origin, tenant, password, "browser-dispatch", ["learner"])
    enroll(trainee, cohort_id, "join-browser-dispatch")
    mentor.set_viewport_size({"width": 390, "height": 820})
    activate(mentor, "分派任务和材料", keyboard=True)
    dialog = mentor.get_by_role("dialog")
    expect(dialog.get_by_text("产线设备点检 · 任务书 v1", exact=True)).to_be_visible()
    expect(dialog.get_by_text("岗位标准 实训技术员 · 量规 v1", exact=True)).to_be_visible()
    expect(dialog.get_by_text(re.compile(r"^班期 spring · 截止 .+ UTC$"))).to_be_visible()
    expect(dialog.get_by_text("每名组员须记录个人贡献。", exact=True)).to_be_visible()
    expect(dialog.get_by_role("status")).to_have_text("1 名组员 · 至少 3 件证据 · 小组必交 1 件，每人必交 2 件")
    activate(mentor, "增加组员", keyboard=True)
    expect(dialog.get_by_role("status")).to_have_text("2 名组员 · 至少 5 件证据 · 小组必交 1 件，每人必交 2 件")
    dialog.get_by_label("组名或个人任务名").fill("浏览器复验组")
    for index, duty in enumerate(("复查传感器", "整理点检记录")):
        member = dialog.get_by_role("group", name="组员").nth(index)
        member.get_by_label("职责").fill(duty)
        member.get_by_label("独立材料").fill("演示材料 · " + duty)
    capture(mentor, "assignment-preview")
    with mentor.expect_response(lambda r: r.url.endswith("/teams") and r.request.method == "POST") as assigned:
        activate(mentor, "保存", keyboard=True)
    assert assigned.value.status == 201, assigned.value.text()
    dispatch = assigned.value.json()
    assert dispatch["brief_rev"] == 1 and len(set(dispatch["assignment_ids"])) == 2
    assigned_rows = mentor.get_by_role("row").filter(has_text="浏览器复验组")
    expect(assigned_rows).to_have_count(2)
    assert "演示材料 · 复查传感器" in assigned_rows.first.inner_text()
    assert "演示材料 · 整理点检记录" in assigned_rows.last.inner_text()
    if evidence_output:
        evidence_output.with_name("browser-deliveries.json").write_text(json.dumps({
            "saved_progress": saved_progress, "versions": [
                {"attempt": receipt["attempt"], "submission_id": receipt["submission_id"], "manifest_digest": receipt["manifest_digest"]}
                for receipt in (fourth, fifth)
            ], "public_cards": public_cards, "assignment_dispatch": dispatch,
            "rubric_frozen": {field: rubric_receipt[field] for field in ("cohort_id", "rubric_rev", "required_dimensions")},
        }, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
    visual = os.getenv("V3_TEST_VISUAL")
    if visual and evidence_output:
        card = '.learner-checkpoint:has(h2:text-is("岗位实训"))'
        options = {"project": "learning-cloud", "target": origin + "/", "content": card + " h2",
                   "control": card + " button", "output": str(evidence_output.parent / "visual"),
                   "storageState": pupil.context.storage_state()}
        subprocess.run(["node", visual], input=json.dumps(options), text=True, encoding="utf-8", check=True)
    cold_load = os.getenv("V3_TEST_COLD_LOAD")
    if cold_load and evidence_output:
        options = {"project": "learning-cloud", "target": origin + "/", "selector": ".learner-checkpoint h2",
                   "expectedText": "岗位实训",
                   "output": str(evidence_output.with_name("cold-load.json")), "storageState": pupil.context.storage_state()}
        subprocess.run(["node", cold_load], input=json.dumps(options), text=True, encoding="utf-8", check=True)
    print("Browser passed: staff selected anonymized PNG and WebM, independent account read measured image pixels and played the clip.")
    assert not errors, errors
    print("Browser passed: learner privacy, mentor approval, third submission, registrar result and independent arbiter ballot.")
    browser.close()
