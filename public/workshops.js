"use strict";

const workshopApi = "/api/workshops";
const workshopPath = (section, id) => workshopApi + "/" + section + "/" + id;
const workshopFields = data => Object.fromEntries(data);
const workshopNumber = (name, label, value = "") => field(name, label, "number", value, {min: 1});
const workshopTools = (...actions) => block("div", "toolbar", ...actions);

function addWorkshopRoom(refresh) {
    practicumForm("新建实训室", [field("code", "场地代码"), field("name", "场地名称"), workshopNumber("stations", "可用工位")],
        workshopApi + "/rooms", "POST", data => ({...workshopFields(data), stations: Number(data.get("stations"))}), refresh);
}

async function scheduleWorkshop(cohort, refresh) {
    const [rooms, staff] = await Promise.all([api(workshopApi + "/rooms"), api(courseworkApi + "/cohorts/" + cohort.id + "/staff")]);
    if (!rooms.items.length) return addWorkshopRoom(() => scheduleWorkshop(cohort, refresh));
    const teachers = staff.items.filter(row => row.duty === "instructor");
    if (!teachers.length) return openForm("先分配讲师", [element("p", "请选择本班讲师后再排课。")], async () => () => showTeachingStaff(cohort), "教学成员");
    const times = [["starts_at","开始","09:00"],["ends_at","结束","11:00"],["checkin_opens","签到开始","08:45"],
        ["checkin_closes","签到截止","09:15"],["checkout_opens","签退开始","10:45"],["checkout_closes","签退截止","11:15"]];
    practicumForm("安排实训场次", [fields(field("reference","场次代码"),field("item_code","实训项代码")),field("title","场次名称"),
        field("room_id","场地","select",rooms.items[0].id,{choices:rooms.items.map(r => [r.id,r.name + " · " + r.stations + " 个工位"])}),
        field("instructor_id","讲师","select",teachers[0].account_id,{choices:teachers.map(t => [t.account_id,t.name])}),
        workshopNumber("seats","计划席位", cohort.capacity),field("is_makeup","补训场次","checkbox",false,{required:false}),
        ...times.map(([key,label,time]) => courseworkTimeField(key,label + "（UTC）",cohort.starts_on + "T" + time))],
        workshopPath("cohorts",cohort.id) + "/sessions","POST", data => {
            const input = workshopFields(data);
            for (const [key] of times) input[key] = courseworkUtc(input[key]);
            for (const key of ["room_id","instructor_id","seats"]) input[key] = Number(input[key]);
            input.is_makeup = data.has("is_makeup");
            return input;
        }, refresh);
}

function showWorkshops(cohort, teaching = false) {
    const path = workshopPath("cohorts",cohort.id);
    const refresh = () => showWorkshops(cohort,teaching);
    return display(teaching ? "teaching" : "cohorts", async () => {
        const {items} = await api(path + "/sessions");
        const actions = workshopTools();
        if (manages()) actions.append(button("新建实训室", () => addWorkshopRoom(refresh)),button("安排场次", () => scheduleWorkshop(cohort,refresh),"primary"));
        if (manages() && items.some(s => !s.is_makeup)) actions.append(button("递补候补",async () => {
            const receipt = await api(path + "/advance","POST");
            await refresh();
            success("本次发出 " + receipt.invited.length + " 份邀请。");
        }));
        const rows = items.map(s => {
            const tools = workshopTools();
            if (teaching || manages()) tools.append(button("带教名单",() => workshopRoster(cohort,s,teaching)));
            if (manages() && s.state === "scheduled") tools.append(button("撤销场次",() => practicumForm("撤销场次 #" + s.id,[field("reason","撤销原因")],
                workshopPath("sessions",s.id) + "/cancel","POST",workshopFields,refresh),"danger"));
            return ["#" + s.id + " " + s.title,s.item_code + (s.is_makeup ? " · 补训" : " · 必到"),courseworkTime(s.starts_at) + " – " + s.ends_at.slice(11,16),
                s.room + " · " + s.seats + " 位",s.instructor,s.cancel_reason || "已排期",tools];
        });
        const view = [back(teaching ? "授课班期" : cohort.name,teaching ? showTeachingCohorts : () => showCohort(cohort.id)),
            heading("现场实训",cohort.name,actions),table(["场次","实训项","时间（UTC）","场地","讲师","状态","办理"],rows,"暂无实训场次。")];
        if (manages() && items.length) {
            const report = await api(path + "/report");
            view.push(element("h2","班级成效"),block("section","metrics",metric("报名",report.registered),metric("到课",report.attended),
                metric("结业",report.completed),metric("签发",report.issued),metric("结业率",report.completion_percent + "%")),
                table(["签发学员","凭证编号","结业记录"], report.credentials.map(c => [c.name,c.serial,"#" + c.completion_id]),"尚未签发资格。"));
        }
        return view;
    });
}

function workshopRoster(cohort,session,teaching) {
    const refresh = () => workshopRoster(cohort,session,teaching);
    return display(teaching ? "teaching" : "cohorts",async () => {
        const path = workshopPath("sessions",session.id) + "/participants";
        const {items} = await api(path);
        return [back("现场实训",() => showWorkshops(cohort,teaching)),heading("带教名单",session.title + " · #" + session.id),
            table(["学员","小组","工位","实训记录"],items.map(p => [p.name,p.group_code || "待分组",p.station || "待分配",
                button("实训记录 #" + p.id,() => showWorkshopParticipant(p.id,refresh,teaching ? "teaching" : "cohorts"),"row-link")]),"暂无已预约的本组学员。")];
    });
}

function showWorkshopRecord(enrollment,roster) {
    const refresh = () => showWorkshopRecord(enrollment,roster);
    const path = workshopPath("enrollments",enrollment.id);
    const state = roster ? "cohorts" : "mine";
    return display(state,async () => {
        const [p,regular] = await Promise.all([api(path + "/progress"),api(workshopPath("cohorts",enrollment.cohort_id) + "/sessions")]);
        const actions = workshopTools();
        if (manages() && !p.completion && p.required) actions.append(button("审核实训结业",() => practicumForm("审核实训结业",
            [field("reason","审核意见")],path + "/complete","POST",data => ({reason:data.get("reason"),reference:"completion-" + enrollment.id}), refresh)));
        const sections = [back("报名回执",() => showEnrollment(enrollment.id,roster)),heading("实训档案","报名 #" + enrollment.id,actions),
            block("section","metrics",metric("必到场次",p.attended + " / " + p.required),metric("观察清单完成",p.observed + " / " + p.required),
                metric("结业记录",p.completion ? "#" + p.completion.id : "待审核")),
            table(["场次","班期","实训项","开始（UTC）","状态","办理"],p.bookings.map(s => ["#" + s.session_id + " " + s.title,"#" + s.cohort_id,
                s.item_code + (s.is_makeup ? " · 补训" : ""),courseworkTime(s.starts_at),s.cancel_reason || "已预约",
                button("实训记录 #" + s.id,() => showWorkshopParticipant(s.id,refresh,state),"row-link")]),"暂无预约记录。")];
        if (["enrolled","studying","completed"].includes(enrollment.state)) {
            const booked = new Set(p.bookings.map(b => b.session_id));
            const remaining = regular.items.filter(s => !s.is_makeup && s.state === "scheduled" && !booked.has(s.id) && s.checkout_closes >= regular.now_at);
            sections.push(element("h2","可预约场次"),table(["实训项","场次","班期","开始（UTC）","预约"],
                [...remaining,...p.available_makeups].map(s => [s.item_code,s.title,s.cohort_name || "#" + enrollment.cohort_id,courseworkTime(s.starts_at),
                    button(s.cohort_name ? "预约补训" : "预约实训",async () => {
                        await api(workshopPath("sessions",s.id) + "/participants","POST",{enrollment_id:enrollment.id});
                        await refresh();
                    })]),"暂无可预约的实训或补训场次。"));
        }
        return sections;
    });
}

async function editWorkshopAssignment(person, refresh) {
    const staff = manages() ? (await api(courseworkApi + "/cohorts/" + person.cohort_id + "/staff")).items.filter(t => t.duty === "instructor")
        : [{account_id: actor.account_id, name: actor.name}];
    const list = Object.entries(person.checklist).map(([code,title]) => code + " " + title).join("\n");
    practicumForm("分配工位与操作清单",[
        field("mentor_id","带教导师","select",person.mentor_id ?? staff[0]?.account_id,{choices:staff.map(t => [t.account_id,t.name])}),
        field("group_code","组代码","text",person.group_code || "",manages() ? {} : {readonly:true}),
        field("station","练习工位","text",person.station || ""),field("checklist","操作清单（每行输入代码、空格和名称）","textarea",list)],
        workshopPath("participants",person.id) + "/assign","POST",data => {
            const checklist = data.get("checklist").trim().split(/\r?\n/).map(line => {
                const [code,...words] = line.trim().split(/\s+/);
                return {code,title:words.join(" ")};
            });
            return {...workshopFields(data),mentor_id:Number(data.get("mentor_id")),checklist};
        },refresh);
}

function workshopAttendanceNote(person, correction, refresh) {
    const controls = [field("reason","事由"),field("evidence_ref","证据编号或出处")];
    if (correction) controls.push(courseworkTimeField("corrected_in","补记签到（UTC）",person.starts_at),
        courseworkTimeField("corrected_out","补记签退（UTC）",person.ends_at));
    const reference = crypto.randomUUID();
    practicumForm(correction ? "更正出勤" : "提交出勤异议",controls,workshopPath("participants",person.id) + (correction ? "/correction" : "/dispute"),"POST",data => {
        const payload = {...workshopFields(data),reference};
        if (correction) {
            payload.corrected_in = courseworkUtc(payload.corrected_in);
            payload.corrected_out = courseworkUtc(payload.corrected_out);
        }
        return payload;
    },refresh);
}

function showWorkshopParticipant(id, previous, screen) {
    const path = workshopPath("participants",id);
    const refresh = () => showWorkshopParticipant(id,previous,screen);
    return display(screen,async () => {
        const p = await api(path);
        const open = p.session_state === "scheduled";
        const own = p.learner_id === actor.account_id;
        const mentor = p.mentor_id === actor.account_id && actor.roles.includes("instructor");
        const actions = workshopTools();
        if (own) {
            if (open) {
                for (const [direction,label] of [["in","签到"],["out","签退"]]) {
                    if (!p.marks.some(m => m.direction === direction)) actions.append(button(label,async () => {
                        const ticket = await api(path + "/ticket","POST",{direction});
                        await api(path + "/mark","POST",ticket);
                        await refresh();
                    },"primary"));
                }
            }
            actions.append(button("提出出勤异议",() => workshopAttendanceNote(p,false,refresh)));
        }
        if (open && manages()) actions.append(button("更正出勤",() => workshopAttendanceNote(p,true,refresh)));
        if (open && (manages() || mentor) && !p.observations.length && p.now_at <= p.ends_at) {
            actions.append(button("分配工位与清单",() => editWorkshopAssignment(p,refresh)));
        }
        const rows = Object.entries(p.checklist).map(([code,title]) => {
            const record = p.observations.find(o => o.step_code === code);
            if (record) return [title,record.score,record.observation,record.evidence_ref,record.digest];
            const control = mentor && open ? button("记录观察",() => practicumForm("记录观察 · " + title,[field("score","得分","number","",{min:0,max:100}),
                field("observation","观察内容","textarea"),field("evidence_ref","证据出处")],path + "/observe","POST",
                data => ({...workshopFields(data),score:Number(data.get("score")),step_code:code}),refresh)) : "待观察";
            return [title,"—",control,"—","—"];
        });
        return [back("返回名单或档案",previous),heading("实训记录 #" + id,"场次 #" + p.session_id + " · " + (p.group_code || "待分组") + " · " + (p.station || "待分配工位"),actions),
            element("h2","出勤窗口"),table(["操作","开始（UTC）","截止（UTC）","原始记录（UTC）"],[["in","签到","checkin"],["out","签退","checkout"]].map(([dir,label,key]) =>
                [label,p[key + "_opens"],p[key + "_closes"],p.marks.find(m => m.direction === dir)?.marked_at ?? "尚无记录"]),""),
            element("h2","操作与观察"),table(["操作","得分","观察","证据","摘要"],rows,"尚未分配操作清单。"),
            element("h2","出勤异议与更正"),table(["类型","事由","证据","补记签到","补记签退"],p.notes.map(n =>
                [n.kind === "dispute" ? "异议" : "更正",n.reason,n.evidence_ref,n.corrected_in || "—",n.corrected_out || "—"]),"暂无异议或更正。")];
    });
}
