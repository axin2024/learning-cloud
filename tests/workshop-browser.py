"""Exercise the workshop admission, makeup, supervision and credential handoff in real Chromium."""
from datetime import datetime, timedelta, timezone
from pathlib import Path
import secrets
import subprocess
import sys

from playwright.sync_api import expect, sync_playwright

from admission_http import Session, create_member, create_tenant, enroll, require_test_database
from enterprise_seats import company
from paths_reports_http import publish_course
from role_qualification_http import assessed_case


def run(browser, origin, output, width):
    errors = []
    tenant = "lab-" + secrets.token_hex(5)
    password = secrets.token_hex(20)
    today = datetime.now(timezone.utc).date()

    def day(offset):
        return str(today + timedelta(days=offset))

    def clock(offset, time):
        subprocess.run(["php", "tests/workshop-browser-clock.php", day(offset) + " " + time + ":00"], check=True)

    def click(page, name):
        page.get_by_role("button", name=name, exact=True).click()

    def login(user):
        page = browser.new_page(viewport={"width": width, "height": 860}, is_mobile=width <= 390, has_touch=width <= 390)
        page.set_default_timeout(6500)
        page.on("pageerror", lambda error: errors.append(str(error)))
        page.goto(origin)
        for label,value in [("学习空间代码",tenant),("邮箱",user + "@example.test"),("密码",password)]:
            page.get_by_label(label).fill(value)
        click(page, "登录")
        page.get_by_role("button",name="退出",exact=True).wait_for()
        return page

    def capture(page, name):
        assert page.evaluate("document.documentElement.scrollWidth === window.innerWidth")
        page.screenshot(path=output / f"{name}-{width}.png",full_page=True)

    def mine(page):
        click(page, "我的报名")
        click(page, "初训班")

    def record(page):
        mine(page)
        click(page, "实训档案")

    clock(-3,"08:00")
    create_tenant(tenant,password)
    admin=Session(origin)
    admin.login(tenant,"admin@example.test",password)
    def person(name,role):
        return create_member(admin,origin,tenant,password,name,[role])
    learner, uid=person("candidate","learner")
    first,_=person("first","learner")
    _,mentor=person("mentor","instructor")
    manager,manager_id=person("supervisor","learner")
    judges=[person("judge-"+suffix,"instructor") for suffix in ("one","two")]
    course=publish_course(admin,"instrument")
    root="/api/workshops"
    def term(code,name):
        cid=admin.call("/api/cohorts","POST",dict(code=code,name=name,course_id=course,starts_on=day(-5),ends_on=day(5),capacity=12,registration_open=True),201)["id"]
        admin.call(f"/api/coursework/cohorts/{cid}/staff/{mentor}","PUT",{"duty":"instructor"})
        return cid
    original=term("initial","初训班")
    remedial=term("makeup","补训班")
    room=admin.call(root+"/rooms","POST",dict(code="lab",name="仪表实训室",stations=1),201)["id"]
    def session(cohort,offset,item,title,makeup=False):
        times={key:day(offset)+"T"+time+":00Z" for key,time in (("starts_at","09:00"),("ends_at","11:00"),("checkin_opens","08:45"),
            ("checkin_closes","09:15"),("checkout_opens","10:45"),("checkout_closes","11:15"))}
        return admin.call(f"{root}/cohorts/{cohort}/sessions","POST",dict(room_id=room,instructor_id=mentor,seats=12,
            item_code=item,reference=item,title=title,is_makeup=makeup,**times),201)["id"]
    initial=session(original,-3,"read","仪表读数")
    session(original,-2,"adjust","独立校准")
    makeup=session(remedial,-1,"adjust","校准补训",True)
    occupied=enroll(first,original,"initial-seat")["id"]
    student=login("candidate")
    for name in ["班期","初训班","加入候补"]:
        click(student,name)
    expect(student.get_by_text("候补顺位",exact=True)).to_be_visible()
    enrollment=learner.call("/api/me/enrollments")["items"][0]["id"]
    first.call(f"/api/enrollments/{occupied}/withdraw","POST")
    mine(student)
    click(student,"确认候补席位")
    expect(student.get_by_text("实训席位已确认。")).to_be_visible()
    record(student)
    student.get_by_role("row").filter(has_text="仪表读数").get_by_role("button",name="预约实训").click()
    registrar=login("admin")
    teacher=login("mentor")

    def progress():
        return learner.call(f"{root}/enrollments/{enrollment}/progress")

    def attend(sid,cohort_name,offset):
        booking=next(b for b in progress()["bookings"] if b["session_id"]==sid)
        label=f"实训记录 #{booking['id']}"
        for name in ["班期",cohort_name,"现场实训"]:
            click(registrar,name)
        row=registrar.get_by_role("row").filter(has_text=f"#{sid} ")
        row.get_by_role("button",name="带教名单").click()
        click(registrar,label)
        click(registrar,"分配工位与清单")
        registrar.get_by_label("组代码").fill("team-a")
        registrar.get_by_label("练习工位").fill("工位一")
        registrar.get_by_role("textbox",name="操作清单（每行输入代码、空格和名称）",exact=True).fill("inspect 核对读数")
        click(registrar,"保存")
        expect(registrar.get_by_text("核对读数",exact=True)).to_be_visible()
        click(student,label)
        clock(offset,"09:00")
        click(student,"签到")
        expect(student.get_by_role("button",name="签到",exact=True)).to_have_count(0)
        click(teacher,"授课班期")
        teacher.get_by_role("row").filter(has_text=cohort_name).get_by_role("button",name="现场带教").click()
        teacher.get_by_role("row").filter(has_text=f"#{sid} ").get_by_role("button",name="带教名单").click()
        click(teacher,label)
        click(teacher,"记录观察")
        for key,value in [("得分","88"),("观察内容","按规程核对读数"),("证据出处","现场记录-"+str(sid))]:
            teacher.get_by_label(key,exact=True).fill(value)
        click(teacher,"保存")
        expect(teacher.get_by_text("按规程核对读数",exact=True)).to_be_visible()
        clock(offset,"11:00")
        click(student,"签退")
        expect(student.get_by_role("button",name="签退",exact=True)).to_have_count(0)

    attend(initial,"初训班",-3)
    clock(-1,"08:00")
    record(student)
    expect(student.get_by_text("1 / 2",exact=True).first).to_be_visible()
    click(student,"预约补训")
    expect(student.get_by_text("校准补训",exact=False).first).to_be_visible()
    attend(makeup,"补训班",-1)
    record(student)
    expect(student.get_by_text("2 / 2",exact=True).first).to_be_visible()
    capture(student,"跨期出勤")
    for name in ["班期","初训班",f"查看 #{enrollment}","实训档案","审核实训结业"]:
        click(registrar,name)
    registrar.get_by_label("审核意见").fill("已核对两个场次的出勤和证据。")
    click(registrar,"保存")
    expect(registrar.get_by_role("button",name="审核实训结业")).to_have_count(0)
    rubric=admin.call("/api/competency/rubrics","POST",dict(code="instrument",title="仪表操作",level="一级",previous_revision=0,
        passing_score=60,arbitration_gap=15,dimensions=[dict(code="inspect",name="核验",weight_pct=100,minimum_score=60,mandatory=True,
        evidence_kind="document",evidence_scope="personal",evidence_requirement="记录页码")]),201,key="publish")["rubric_id"]
    _,case,_=assessed_case(admin,learner,uid,judges,original,rubric,1)
    grant=admin.call(case+"/credential","POST",{"valid_days":365},201,key="sign")
    employer=company(admin,"instrument-team")
    base=f"/api/companies/{employer}"
    admin.call(base+f"/administrators/{manager_id}","PUT",{"enabled":True})
    manager.login(tenant,"supervisor@example.test",password)
    dept=admin.call(base+"/departments","POST",dict(code="quality",name="质量组"),201)["id"]
    admin.call(base+"/learners","POST",{"department_id":dept,"learner_ids":[uid]})
    foundation=publish_course(admin,"foundation")
    path=admin.call("/api/learning-paths","POST",dict(code="skill",title="现场资格",description="完成两项练习",course_ids=[foundation,course]),201)["id"]
    admin.call(f"/api/learning-paths/{path}/publish","POST",{"version":1})
    q=base+"/qualifications"
    manager.call(q+"/policies","POST",dict(role_code="operator",path_id=path,rubric_id=rubric,transition_rubrics=[],
        training_days=20,lead_days=30,previous_revision=0,effective_on=day(-1)),201,key="policy")
    manager.call(q+"/events","POST",dict(events=[dict(event_key="employee",learner_id=uid,department_id=dept,role_code="operator",
        source_version=1,effective_on=day(-1),evidence_ref="HR-contract")]),201,key="role")
    clock(0,"08:00")
    boss=login("supervisor")
    for name in ["企业购课","instrument-team","持续岗位资格","团队资格一览","candidate"]:
        click(boss,name)
    expect(boss.get_by_text(f"班期 #{remedial} · 来源场次 #{makeup}",exact=True)).to_be_visible()
    capture(boss,"主管资格来源")
    assert progress()["completion"]["digest"]==manager.call(q+"/team")["items"][0]["credential"]["workshop_source"]["digest"]
    for page in [boss,teacher,student,registrar]:
        page.context.close()
    assert not errors,errors
    print(f"{width}px: confirmed FIFO invitation, attendance # {initial} and makeup # {makeup}, mentor observations, reviewed completion, native credential #{grant['credential_id']} read by scoped supervisor",flush=True)


if __name__=="__main__":
    require_test_database()
    output=Path(sys.argv[2])
    output.mkdir(parents=True,exist_ok=True)
    with sync_playwright() as driver:
        browser=driver.chromium.launch(channel="chrome",headless=True)
        for width in (1440,390):
            run(browser,sys.argv[1],output,width)
        browser.close()
