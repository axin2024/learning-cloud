"use strict";

const qualificationStates = {valid: "有效", expiring: "临期", missing: "欠缺", exempt: "免修"};
const qualificationReasons = {
    required_version: "当前要求版本", accepted_transition: "认可的过渡版本", approved_exemption: "已批准免修",
    no_accepted_credential: "缺少认可的资格", expired: "凭证已到期", revoked: "凭证已撤销", no_policy: "尚未发布岗位策略",
    older_source_version: "低于已回读的人事版本", effective_date_regressed: "生效日早于已接收的记录",
};
const qualificationTaskStates = {open: "待完成", completed: "已完成", closed: "岗位任务已结束"};
const qualificationRoot = (company) => `${companyUrl(company.id)}/qualifications`;
const qualificationDate = () => new Date().toISOString().slice(0, 10);
const qualificationTaskKind = (kind) => kind === "initial" ? "必修路径" : "复训周期";
const qualificationCredential = (credential) => credential
    ? `${credential.qualification} Q${credential.rubric_revision} · 凭证 #${credential.id}` : "暂无凭证";

function showRoleQualifications(company, after = 0, observed = null) {
    const root = qualificationRoot(company);
    return display("companies", async () => {
        const page = await api(`${root}/policies?after=${after}`);
        const actions = block("div", "toolbar",
            button("团队资格一览", () => showTeamQualifications(company)),
            button("岗位策略预览", (event) => run(event.currentTarget, () => previewRolePolicy(company)), "primary"),
            button("导入岗位事件", () => importRoleEvents(company)),
            button("待核对事件", () => showQualificationReview(company)),
            button("扫描复训", (event) => scanQualifications(event.currentTarget, company)));
        const panels = [
            back(company.name, () => showCompany(company.id)), heading("持续岗位资格", company.name, actions),
            paginated(["岗位", "策略版本", "批准生效日", "必修路径", "标准 / 认可量规编号", "提前复训"],
                page, page.items.map((p) => [p.role_code, p.revision, p.effective_on, p.learning_path,
                    `Q${p.rubric_revision} / ${p.accepted_rubrics.join("、")}`, `${p.lead_days} 天`]),
                "暂无批准的岗位资格策略。", after, (cursor) => showRoleQualifications(company, cursor)),
        ];
        if (observed) panels.push(block("section", "surface",
            element("h2", "扫描回执"),
            table(["UTC 时间", "新建", "完成", "结束"], [[observed.as_of, observed.opened, observed.completed, observed.closed]], ""),
            ...(observed.next_after ? [button("扫描下一批", (event) => scanQualifications(event.currentTarget, company, observed.next_after))] : [])));
        return panels;
    });
}

async function scanQualifications(control, company, after = 0) {
    return run(control, async () => {
        const result = await api(qualificationRoot(company) + "/scan", "POST", {after});
        await showRoleQualifications(company, 0, result);
    });
}

async function previewRolePolicy(company) {
    const root = qualificationRoot(company);
    const [paths, rubrics] = await Promise.all([api(root + "/options?catalog=paths"), api(root + "/options?catalog=rubrics")]);
    const suggestions = (id, items, label) => {
        const list = element("datalist");
        list.id = id;
        for (const item of items) {
            const option = element("option", label(item));
            option.value = item.id;
            list.append(option);
        }
        return list;
    };
    openForm("岗位策略预览", [
        fields(field("role_code", "岗位代码"), field("previous_revision", "上一策略版本", "number", 0, {min: 0})),
        fields(field("path_id", "已发布学习路径编号", "number", "", {min: 1, list: "qualification-paths"}),
            field("rubric_id", "要求量规编号", "number", "", {min: 1, list: "qualification-rubrics"})),
        suggestions("qualification-paths", paths.items, (item) => item.title),
        suggestions("qualification-rubrics", rubrics.items, (item) => `${item.title} · ${item.code} Q${item.revision}`),
        field("transition_rubrics", "过渡量规编号（逗号分隔）", "text", "", {required: false}),
        fields(field("training_days", "必修完成时限（天）", "number", 30, {min: 1, max: 3650}),
            field("lead_days", "提前复训（天）", "number", 30, {min: 1, max: 365})),
        field("effective_on", "批准生效日（UTC）", "date", qualificationDate()),
    ], async (form) => {
        const proposal = Object.fromEntries(form);
        for (const fieldName of ["previous_revision", "path_id", "rubric_id", "training_days", "lead_days"]) {
            proposal[fieldName] = Number(proposal[fieldName]);
        }
        proposal.transition_rubrics = proposal.transition_rubrics.split(",").map((entry) => entry.trim()).filter(Boolean).map(Number);
        const first = await api(root + "/preview", "POST", proposal);
        return () => showPolicyPreview(company, proposal, 0, first);
    }, "查看人员与任务预览");
}

function showPolicyPreview(company, proposal, after = 0, first = null) {
    return display("companies", async () => {
        const root = qualificationRoot(company);
        const page = first ?? await api(`${root}/preview?after=${after}`, "POST", proposal);
        const key = crypto.randomUUID();
        const approve = (event) => run(event.currentTarget, async () => {
            const policy = await api(root + "/policies", "POST", proposal, key);
            await showRoleQualifications(company);
            success(`策略版本 ${policy.revision} 已批准，${policy.effective_on} 生效。`);
        });
        return [back("持续岗位资格", () => showRoleQualifications(company)),
            heading("批准前预览", `${proposal.role_code} · ${page.as_of} UTC`, button("批准并发布策略", approve, "primary")),
            paginated(["人员", "人事版本", "现有资格", "判定", "待创建任务"], page, page.items.map((row) => [
                row.learner, row.source_version, qualificationCredential(row.credential), qualificationStates[row.status],
                row.task_needed ? "需要" : "—",
            ]), "此生效日暂无符合岗位的人员。", after, (cursor) => showPolicyPreview(company, proposal, cursor))];
    });
}

function importRoleEvents(company) {
    const key = crypto.randomUUID();
    openForm("导入岗位事件", [
        field("file", "岗位事件 JSON 文件", "file", "", {accept: "application/json,.json"}),
    ], async (form) => {
        const file = form.get("file");
        if (file.size > 250000) throw new Error("invalid_input");
        const raw = JSON.parse(await file.text());
        const result = await api(qualificationRoot(company) + "/events", "POST", Array.isArray(raw) ? {events: raw} : raw, key);
        return () => display("companies", async () => [
            back("持续岗位资格", () => showRoleQualifications(company)), heading("岗位事件回执", company.name),
            block("div", "surface", table(["事件号", "状态", "说明"], result.items.map((r) => [
                r.event_key, r.disposition === "accepted" ? "已接收" : "待核对",
                r.replayed ? "已存在的原回执" : qualificationReasons[r.review_reason],
            ]), "暂无事件。")),
        ]);
    }, "导入");
}

function showQualificationReview(company, after = 0) {
    return display("companies", async () => {
        const page = await api(`${qualificationRoot(company)}/review?after=${after}`);
        return [back("持续岗位资格", () => showRoleQualifications(company)), heading("待核对事件", company.name),
            paginated(["事件号", "员工编号", "岗位版本", "生效日", "原因", "原始凭据"], page,
                page.items.map((r) => [r.event_key, r.learner_id, r.source_version, r.effective_on, qualificationReasons[r.review_reason], r.evidence_ref]),
                "暂无待核对的事件。", after, (cursor) => showQualificationReview(company, cursor))];
    });
}

function showTeamQualifications(company, day = qualificationDate(), after = 0) {
    return display("companies", async () => {
        const path = `${qualificationRoot(company)}/team?on=${day}&after=${after}`;
        const page = await api(path);
        const filter = block("form", "toolbar", field("day", "回查日期（UTC）", "date", day, {max: qualificationDate()}));
        const submit = element("button", "查看日期");
        submit.type = "submit";
        filter.append(submit);
        filter.addEventListener("submit", (event) => {
            event.preventDefault();
            showTeamQualifications(company, new FormData(filter).get("day"));
        });
        return [back("持续岗位资格", () => showRoleQualifications(company)), heading("团队资格一览", company.name,
            button("登记限期免修", () => createQualificationExemption(company, day))), filter,
            paginated(["员工", "部门 · 岗位", "策略 / 任职版本", "判定", "资格凭据", "原因"],
                page, page.items.map((row) => [button(row.learner, () => showQualificationDetail(company, day, row), "row-link"),
                    `${row.department} · ${row.role_code}`, `${row.policy?.revision ?? "—"} / ${row.source_version}`,
                    qualificationStates[row.status], qualificationCredential(row.credential), qualificationReasons[row.reason]]),
                "该日期暂无任职记录。", after, (cursor) => showTeamQualifications(company, day, cursor))];
    });
}

function showQualificationDetail(company, day, row) {
    return display("companies", async () => {
        const data = await api(`${qualificationRoot(company)}/team?on=${day}&learner_id=${row.learner_id}`);
        const item = data.items[0];
        return [back("团队资格一览", () => showTeamQualifications(company, day)),
            heading(item.learner, `${item.department} · ${item.role_code} · ${qualificationStates[item.status]}`),
            block("div", "surface", table(["依据", "值"], qualificationFacts(item), ""))];
    });
}

function createQualificationExemption(company, day) {
    practicumForm("登记限期免修", [
        field("learner_id", "员工编号", "number", "", {min: 1}),
        fields(field("starts_on", "开始日", "date", qualificationDate()), field("ends_before", "截止日（不含）", "date")),
        field("reason", "免修理由", "textarea", "", {maxlength: 500}),
        field("evidence_ref", "免修审批凭据", "text", "", {maxlength: 160}),
    ], qualificationRoot(company) + "/exemptions", "POST",
    (form) => ({...Object.fromEntries(form), learner_id: Number(form.get("learner_id"))}),
    () => showTeamQualifications(company, day));
}

function qualificationFacts(item) {
    const rows = [["任职版本", item.source_version], ["任职生效日", item.effective_on], ["来源凭据", item.evidence_ref],
        ["资格策略", item.policy?.revision ?? "—"], ["判定", qualificationReasons[item.reason]],
        ["资格", qualificationCredential(item.credential)]];
    if (item.credential) rows.push(["签发时间（UTC）", item.credential.issued_at], ["到期时间（UTC）", item.credential.expires_at ?? "—"],
        ["实训凭据", `评审 #${item.credential.case_id} · 提交 #${item.credential.submission_id}`]);
    const source = item.credential?.workshop_source;
    if (source) {
        for (const session of source.sessions) rows.push([session.item_code, "班期 #" + session.cohort_id + " · 来源场次 #" + session.session_id]);
        rows.push(["结业记录 #" + source.completion_id, source.digest]);
    }
    if (item.exemption) rows.push(["免修区间", `${item.exemption.starts_on} – ${item.exemption.ends_before}（不含）`],
        ["批准人编号", item.exemption.approved_by], ["免修理由", item.exemption.reason], ["审批凭据", item.exemption.evidence_ref]);
    return rows;
}

function showMyRoleQualifications() {
    return display("role-qualifications", async () => {
        const data = await api("/api/me/role-qualifications");
        const cards = data.items.map((item) => {
            const nodes = [
                element("h2", `${item.company.name} · ${item.assignment.role_code}`),
                table(["依据", "值"], qualificationFacts({...item, ...item.assignment}), ""),
            ];
            if (item.policy) nodes.push(
                button("打开必修学习路径", () => showLearningPath(item.policy.path_id), "primary"),
                table(["必修课程", "学习状态"], item.steps.map((step) => [step.title, step.completed ? "已完成" : "待学习"]), "暂无课程。"),
                table(["任务", "截止日"], item.tasks.map((task) => [qualificationTaskKind(task.kind), task.due_on]), "当前没有待办。"));
            return block("section", "surface", ...nodes);
        });
        return [heading("我的岗位资格"), ...(cards.length ? cards : [element("p", "当前没有已生效的岗位安排。")]),
            block("section", "surface", element("h2", "岗位任务历史"),
                table(["公司 · 岗位", "任务", "截止日", "状态"], data.task_history.map((task) => [
                    `${task.company} · ${task.role_code} / ${task.revision}`, qualificationTaskKind(task.kind), task.due_on, qualificationTaskStates[task.state],
                ]), "暂无岗位任务记录。"))];
    });
}
