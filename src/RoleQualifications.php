<?php
declare(strict_types=1);

namespace LearningCloud;

final readonly class RoleQualifications
{
    public function __construct(private Store $store, private Companies $companies, private Audit $audit)
    {
    }

    public function policies(Actor $actor, int $company, int $after): array
    {
        $this->companies->scope($actor, $company);
        $rows = $this->store->all(
            'SELECT p.id,p.role_code,p.revision,p.effective_on,p.training_days,p.lead_days,p.path_id,p.rubric_id,
                    l.title AS learning_path,r.title AS qualification,r.revision AS rubric_revision,
                    p.approved_at,p.approved_by
             FROM qualification_policies p JOIN learning_paths l ON l.tenant_id=p.tenant_id AND l.id=p.path_id
             JOIN rubric_revisions r ON r.tenant_id=p.tenant_id AND r.id=p.rubric_id
             WHERE p.tenant_id=? AND p.company_id=? AND p.id>? ORDER BY p.id LIMIT 51',
            [$actor->tenantId, $company, $after],
        );
        foreach ($rows as &$row) {
            $row += $this->policyRubrics($actor->tenantId, $company, (int) $row['id']);
        }
        return self::page($rows);
    }

    public function options(Actor $actor, int $company, string $catalog, int $after): array
    {
        $this->companies->scope($actor, $company);
        $sql = match ($catalog) {
            'paths' => 'SELECT id,title FROM learning_paths WHERE tenant_id=? AND id>? AND published_at IS NOT NULL ORDER BY id LIMIT 51',
            'rubrics' => 'SELECT r.id,r.title,r.revision,s.code FROM rubric_revisions r
                JOIN competency_standards s ON s.tenant_id=r.tenant_id AND s.id=r.standard_id
                WHERE r.tenant_id=? AND r.id>? ORDER BY r.id LIMIT 51',
            default => throw new Problem(422, 'invalid_input', ['field' => 'catalog']),
        };
        return self::page($this->store->all($sql, [$actor->tenantId, $after]));
    }

    public function preview(Actor $actor, int $company, array $input, int $after): array
    {
        $this->companies->scope($actor, $company);
        $policy = $this->policyTerms($actor->tenantId, $input);
        $at = max($this->clock(), $policy['effective_on'] . ' 00:00:00.000000');
        $rows = $this->members($actor->tenantId, $company, $at, $after, $policy['role_code']);
        $evidence = new QualificationEvidence($this->store);
        foreach ($rows as &$row) {
            $row += $evidence->status($actor->tenantId, (int) $row['learner_id'], $policy, $at);
            $row['task_needed'] = $row['status'] === 'missing' || $row['status'] === 'expiring';
        }
        return self::page($rows, 'learner_id') + ['proposal' => $policy, 'as_of' => $at];
    }

    public function publish(Actor $actor, int $company, array $input): array
    {
        $this->companies->lock($actor, $company);
        $policy = $this->policyTerms($actor->tenantId, $input);
        $scope = [$actor->tenantId, $company, $policy['role_code']];
        $prior = $this->store->one(
            'SELECT revision,effective_on FROM qualification_policies WHERE tenant_id=? AND company_id=? AND role_code=?
             ORDER BY revision DESC LIMIT 1', $scope,
        );
        if ((int) ($prior['revision'] ?? 0) !== $policy['previous_revision']) {
            throw new Problem(409, 'qualification_policy_revision_changed');
        }
        if ($policy['effective_on'] < substr($this->clock(), 0, 10)
            || ($prior !== null && $prior['effective_on'] >= $policy['effective_on'])) {
            throw new Problem(422, 'qualification_effective_date_invalid');
        }
        $revision = $policy['previous_revision'] + 1;
        $id = $this->store->insert('INSERT INTO qualification_policies
            (tenant_id,company_id,role_code,revision,effective_on,path_id,rubric_id,training_days,lead_days,approved_by)
            VALUES (?,?,?,?,?,?,?,?,?,?)',
            [...$scope, $revision, $policy['effective_on'], $policy['path_id'], $policy['rubric_id'],
                $policy['training_days'], $policy['lead_days'], $actor->accountId],
        );
        foreach ($policy['accepted_rubrics'] as $rubric) {
            $this->store->execute('INSERT INTO qualification_policy_rubrics (tenant_id,company_id,policy_id,rubric_id) VALUES (?,?,?,?)',
                [$actor->tenantId, $company, $id, $rubric]);
        }
        $result = ['id' => $id, 'revision' => $revision] + $policy;
        $this->audit->record($actor, 'qualification_policy', $id, 'approved', $result);
        $at = $this->clock();
        if ($policy['effective_on'] <= substr($at, 0, 10)) {
            $page = self::page($this->members($actor->tenantId, $company, $at, 0, $policy['role_code']), 'learner_id');
            foreach ($page['items'] as $assignment) {
                $this->synchronize($actor->tenantId, $company, $assignment, $at);
            }
        }
        return $result;
    }

    public function scan(Actor $actor, int $company, int $after): array
    {
        return $this->store->transaction(function () use ($actor, $company, $after): array {
            $this->companies->lock($actor, $company);
            return $this->scanPage($actor->tenantId, $company, $after);
        });
    }

    public function sweep(): array
    {
        $companies = $this->store->all('SELECT DISTINCT tenant_id,company_id FROM qualification_policies
            WHERE effective_on<=UTC_DATE() ORDER BY tenant_id,company_id');
        $totals = ['opened' => 0, 'completed' => 0, 'closed' => 0];
        foreach ($companies as ['tenant_id' => $tenant, 'company_id' => $company]) {
            $after = 0;
            do {
                $result = $this->store->transaction(function () use ($tenant, $company, $after): array {
                    $this->store->one('SELECT id FROM companies WHERE tenant_id=? AND id=? FOR UPDATE', [$tenant, $company]);
                    return $this->scanPage($tenant, $company, $after);
                });
                foreach (array_keys($totals) as $key) {
                    $totals[$key] += $result[$key];
                }
                $after = $result['next_after'];
            } while ($after !== null);
        }
        return $totals + ['companies' => count($companies)];
    }

    private function scanPage(int $tenant, int $company, int $after): array
    {
        $at = $this->clock();
        $page = self::page($this->members($tenant, $company, $at, $after, departed: true), 'learner_id');
        $result = ['opened' => 0, 'completed' => 0, 'closed' => 0, 'as_of' => $at, 'next_after' => $page['next_after']];
        foreach ($page['items'] as $assignment) {
            foreach ($this->synchronize($tenant, $company, $assignment, $at) as $state => $count) {
                $result[$state] += $count;
            }
        }
        return $result;
    }

    private function policyTerms(int $tenant, array $input): array
    {
        $role = Input::slug($input, 'role_code');
        $path = Input::integer($input, 'path_id', 1);
        $rubric = Input::integer($input, 'rubric_id', 1);
        $known = $this->store->one('SELECT standard_id FROM rubric_revisions WHERE tenant_id=? AND id=?', [$tenant, $rubric]);
        if ($known === null || !$this->store->one('SELECT 1 FROM learning_paths WHERE tenant_id=? AND id=? AND published_at IS NOT NULL', [$tenant, $path])) {
            throw new Problem(422, 'published_path_and_rubric_required');
        }
        $accepted = [$rubric];
        foreach (Input::list($input, 'transition_rubrics', 0, 12) as $value) {
            $id = Input::integer(['rubric_id' => $value], 'rubric_id', 1);
            if (!$this->store->one('SELECT 1 FROM rubric_revisions WHERE tenant_id=? AND standard_id=? AND id=?',
                [$tenant, $known['standard_id'], $id])) {
                throw new Problem(422, 'transition_rubric_standard_mismatch');
            }
            $accepted[] = $id;
        }
        return ['role_code' => $role, 'path_id' => $path, 'rubric_id' => $rubric,
            'accepted_rubrics' => array_values(array_unique($accepted)), 'effective_on' => Input::date($input, 'effective_on'),
            'training_days' => Input::integer($input, 'training_days', 1, 3650), 'lead_days' => Input::integer($input, 'lead_days', 1, 365),
            'previous_revision' => Input::integer($input, 'previous_revision', 0)];
    }

    public function import(Actor $actor, int $company, array $input): array
    {
        $this->companies->lock($actor, $company);
        $tenant = $actor->tenantId;
        $results = [];
        $touched = [];
        foreach (Input::list($input, 'events', 1, 200) as $item) {
            if (!is_array($item)) {
                throw new Problem(422, 'invalid_input', ['field' => 'events']);
            }
            $key = Input::slug($item, 'event_key');
            $event = ['learner_id' => Input::integer($item, 'learner_id', 1),
                'department_id' => Input::integer($item, 'department_id', 1),
                'role_code' => array_key_exists('role_code', $item) && $item['role_code'] === null ? null : Input::slug($item, 'role_code'),
                'source_version' => Input::integer($item, 'source_version', 1), 'effective_on' => Input::date($item, 'effective_on'),
                'evidence_ref' => Input::string($item, 'evidence_ref', 160)];
            $prior = $this->store->one('SELECT id,learner_id,department_id,role_code,source_version,effective_on,evidence_ref,disposition,review_reason
                FROM qualification_role_events WHERE tenant_id=? AND company_id=? AND event_key=?', [$tenant, $company, $key]);
            if ($prior !== null) {
                if (array_intersect_key($prior, $event) != $event) {
                    throw new Problem(409, 'qualification_event_conflict', ['event_key' => $key]);
                }
                $results[] = ['id' => $prior['id'], 'event_key' => $key, 'disposition' => $prior['disposition'],
                    'review_reason' => $prior['review_reason'], 'replayed' => true];
                continue;
            }
            $learner = $event['learner_id'];
            if (!$this->store->one('SELECT 1 FROM company_learners WHERE tenant_id=? AND company_id=? AND learner_id=?',
                [$tenant, $company, $learner]) || !$this->store->one('SELECT 1 FROM company_departments WHERE tenant_id=? AND company_id=? AND id=?',
                    [$tenant, $company, $event['department_id']])) {
                throw new Problem(404, 'company_learner_or_department_not_found');
            }
            $latest = $this->store->one("SELECT source_version,effective_on FROM qualification_role_events
                WHERE tenant_id=? AND company_id=? AND learner_id=? AND disposition='accepted' ORDER BY accepted_version DESC LIMIT 1",
                [$tenant, $company, $learner]);
            $reason = match (true) {
                $latest === null => null,
                $latest['source_version'] >= $event['source_version'] => 'older_source_version',
                $latest['effective_on'] > $event['effective_on'] => 'effective_date_regressed',
                default => null,
            };
            $state = $reason === null ? 'accepted' : 'review';
            $id = $this->store->insert('INSERT INTO qualification_role_events
                (tenant_id,company_id,event_key,learner_id,department_id,role_code,source_version,effective_on,evidence_ref,recorded_by,disposition,review_reason)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?)', [$tenant, $company, $key, ...array_values($event), $actor->accountId, $state, $reason]);
            $this->audit->record($actor, 'qualification_role_event', $id, $state, ['event_key' => $key, 'source_version' => $event['source_version'], 'review_reason' => $reason]);
            $results[] = ['id' => $id, 'event_key' => $key, 'disposition' => $state, 'review_reason' => $reason, 'replayed' => false];
            if ($reason === null) {
                $touched[$learner] = $learner;
            }
        }
        $at = $this->clock();
        foreach ($touched as $learner) {
            $assignment = $this->assignment($tenant, $company, $learner, $at);
            if ($assignment !== null) {
                $this->synchronize($tenant, $company, $assignment, $at);
            }
        }
        return ['items' => $results];
    }

    public function review(Actor $actor, int $company, int $after): array
    {
        $this->companies->scope($actor, $company);
        return self::page($this->store->all("SELECT id,event_key,learner_id,department_id,role_code,source_version,effective_on,
            evidence_ref,recorded_by,recorded_at,review_reason FROM qualification_role_events
            WHERE tenant_id=? AND company_id=? AND disposition='review' AND id>? ORDER BY id LIMIT 51", [$actor->tenantId, $company, $after]));
    }

    public function team(Actor $actor, int $company, int $after, array $query): array
    {
        $this->companies->scope($actor, $company);
        $now = $this->clock();
        $date = isset($query['on']) ? Input::date($query, 'on') : substr($now, 0, 10);
        if ($date > substr($now, 0, 10)) {
            throw new Problem(422, 'qualification_report_date_in_future');
        }
        $at = min($now, $date . ' 23:59:59.999999');
        $learner = isset($query['learner_id']) ? self::queryId($query['learner_id'], 'learner_id') : 0;
        $rows = $this->members($actor->tenantId, $company, $at, $after, learner: $learner);
        foreach ($rows as &$row) {
            $row += $this->case($actor->tenantId, $company, $row, $at);
        }
        if ($learner !== 0 && $rows === []) {
            throw new Problem(404, 'qualification_assignment_not_found');
        }
        return self::page($rows, 'learner_id') + ['as_of' => $at];
    }

    public function exemption(Actor $actor, int $company, array $input): array
    {
        $this->companies->lock($actor, $company);
        $learner = Input::integer($input, 'learner_id', 1);
        $start = Input::date($input, 'starts_on');
        $end = Input::date($input, 'ends_before');
        $reason = Input::string($input, 'reason', 500);
        $reference = Input::string($input, 'evidence_ref', 160);
        $now = $this->clock();
        if ($end <= $start || $start < substr($now, 0, 10)) {
            throw new Problem(422, 'qualification_exemption_dates_invalid');
        }
        $assignment = $this->assignment($actor->tenantId, $company, $learner, $start . ' 23:59:59.999999');
        $policy = $assignment ? $this->activePolicy($actor->tenantId, $company, $assignment['role_code'], $start) : null;
        if ($policy === null) {
            throw new Problem(404, 'qualification_assignment_not_found');
        }
        $scope = [$actor->tenantId, $company, $assignment['id'], $policy['id']];
        if ($this->store->one('SELECT 1 FROM qualification_exemptions WHERE tenant_id=? AND company_id=? AND role_event_id=? AND policy_id=?
            AND starts_on<? AND ends_before>? LIMIT 1', [...$scope, $end, $start])) {
            throw new Problem(409, 'qualification_exemption_overlaps');
        }
        $id = $this->store->insert('INSERT INTO qualification_exemptions
            (tenant_id,company_id,role_event_id,policy_id,starts_on,ends_before,reason,evidence_ref,approved_by)
            VALUES (?,?,?,?,?,?,?,?,?)', [...$scope, $start, $end, $reason, $reference, $actor->accountId]);
        $this->audit->record($actor, 'qualification_exemption', $id, 'approved', ['learner_id' => $learner, 'starts_on' => $start, 'ends_before' => $end, 'evidence_ref' => $reference]);
        return ['id' => $id, 'learner_id' => $learner, 'policy_id' => $policy['id'], 'starts_on' => $start, 'ends_before' => $end];
    }

    public function mine(Actor $actor): array
    {
        if (!$actor->has('learner')) {
            throw new Problem(403, 'learner_required');
        }
        $at = $this->clock();
        $tenant = $actor->tenantId;
        $companies = $this->store->all('SELECT c.id,c.name FROM company_learners l
            JOIN companies c ON c.tenant_id=l.tenant_id AND c.id=l.company_id
            WHERE l.tenant_id=? AND l.learner_id=? ORDER BY c.id', [$tenant, $actor->accountId]);
        $items = [];
        foreach ($companies as $company) {
            $id = (int) $company['id'];
            $assignment = $this->assignment($tenant, $id, $actor->accountId, $at);
            if ($assignment === null || $assignment['role_code'] === null) {
                continue;
            }
            $row = $this->case($tenant, $id, $assignment, $at);
            if ($row['policy'] !== null) {
                $row['steps'] = (new QualificationEvidence($this->store))->courseSteps($tenant, $actor->accountId, $row['policy']['path_id'], $at);
                $row['tasks'] = $row['status'] === 'exempt' ? [] : $this->store->all("SELECT id,kind,due_on,state,prior_credential_id
                    FROM qualification_tasks WHERE tenant_id=? AND company_id=? AND learner_id=? AND policy_id=? AND state='open' ORDER BY id",
                    [$tenant, $id, $actor->accountId, $row['policy']['id']]);
                $row['tasks'] = array_values(array_filter($row['tasks'], fn ($task) => !$this->canComplete($row, $task)));
            }
            $items[] = $row + ['company' => $company, 'assignment' => $assignment];
        }
        $history = $this->store->all("SELECT q.id,c.name AS company,p.role_code,p.revision,q.kind,q.due_on,q.state,q.opened_at,q.finished_at,
                q.completed_credential_id,q.prior_credential_id
            FROM qualification_tasks q JOIN companies c ON c.tenant_id=q.tenant_id AND c.id=q.company_id
            JOIN qualification_policies p ON p.tenant_id=q.tenant_id AND p.company_id=q.company_id AND p.id=q.policy_id
            WHERE q.tenant_id=? AND q.learner_id=? ORDER BY q.id DESC LIMIT 100", [$tenant, $actor->accountId]);
        return ['items' => $items, 'task_history' => $history];
    }

    private function policyRubrics(int $tenant, int $company, int $id): array
    {
        return ['accepted_rubrics' => array_column($this->store->all('SELECT rubric_id FROM qualification_policy_rubrics
            WHERE tenant_id=? AND company_id=? AND policy_id=? ORDER BY rubric_id', [$tenant, $company, $id]), 'rubric_id')];
    }

    private function activePolicy(int $tenant, int $company, ?string $role, string $day): ?array
    {
        if ($role === null) {
            return null;
        }
        $policy = $this->store->one(
            'SELECT p.id,p.role_code,p.revision,p.effective_on,p.path_id,p.rubric_id,p.training_days,p.lead_days,
                    l.title AS learning_path,r.title AS qualification,r.revision AS rubric_revision
             FROM qualification_policies p JOIN learning_paths l ON l.tenant_id=p.tenant_id AND l.id=p.path_id
             JOIN rubric_revisions r ON r.tenant_id=p.tenant_id AND r.id=p.rubric_id
             WHERE p.tenant_id=? AND p.company_id=? AND p.role_code=? AND p.effective_on<=?
             ORDER BY p.effective_on DESC,p.revision DESC LIMIT 1', [$tenant, $company, $role, $day],
        );
        return $policy === null ? null : $policy + $this->policyRubrics($tenant, $company, (int) $policy['id']);
    }

    private function assignment(int $tenant, int $company, int $learner, string $at): ?array
    {
        return $this->store->one("SELECT id,learner_id,department_id,role_code,source_version,effective_on,evidence_ref
            FROM qualification_role_events WHERE tenant_id=? AND company_id=? AND learner_id=? AND disposition='accepted' AND effective_on<=?
            ORDER BY effective_on DESC,source_version DESC LIMIT 1", [$tenant, $company, $learner, substr($at, 0, 10)]);
    }

    private function members(int $tenant, int $company, string $at, int $after, ?string $role = null, int $learner = 0, bool $departed = false): array
    {
        return $this->store->all(
            "WITH ranked AS (
                SELECT e.id,e.learner_id,e.department_id,e.role_code,e.source_version,e.effective_on,e.evidence_ref,
                    ROW_NUMBER() OVER (PARTITION BY e.learner_id ORDER BY e.effective_on DESC,e.source_version DESC) AS pos
                FROM qualification_role_events e WHERE e.tenant_id=? AND e.company_id=? AND e.disposition='accepted'
                    AND e.effective_on<=? AND e.learner_id>? AND (?=0 OR e.learner_id=?)
             ) SELECT e.id,e.learner_id,e.department_id,e.role_code,e.source_version,e.effective_on,e.evidence_ref,a.name AS learner,d.name AS department
             FROM ranked e JOIN accounts a ON a.tenant_id=? AND a.id=e.learner_id
             JOIN company_departments d ON d.tenant_id=a.tenant_id AND d.company_id=? AND d.id=e.department_id
             WHERE e.pos=1 AND (? OR e.role_code IS NOT NULL) AND (? IS NULL OR e.role_code=?)
             ORDER BY e.learner_id LIMIT 51",
            [$tenant, $company, substr($at, 0, 10), $after, $learner, $learner, $tenant, $company, $departed, $role, $role],
        );
    }

    private function case(int $tenant, int $company, array $assignment, string $at): array
    {
        $day = substr($at, 0, 10);
        $policy = $this->activePolicy($tenant, $company, $assignment['role_code'], $day);
        if ($policy === null) {
            return ['status' => 'missing', 'reason' => 'no_policy', 'policy' => null, 'credential' => null, 'exemption' => null];
        }
        $exemption = $this->store->one('SELECT id,starts_on,ends_before,approved_by,approved_at,reason,evidence_ref
            FROM qualification_exemptions WHERE tenant_id=? AND company_id=? AND role_event_id=? AND policy_id=?
                AND starts_on<=? AND ends_before>? AND approved_at<=? ORDER BY starts_on DESC LIMIT 1',
            [$tenant, $company, $assignment['id'], $policy['id'], $day, $day, $at],
        );
        $evidence = new QualificationEvidence($this->store);
        $status = $evidence->status($tenant, (int) $assignment['learner_id'], $policy, $at);
        if ($exemption !== null) {
            $status['status'] = 'exempt';
            $status['reason'] = 'approved_exemption';
        }
        return $status + ['policy' => $policy, 'exemption' => $exemption];
    }

    private function synchronize(int $tenant, int $company, array $assignment, string $at): array
    {
        $case = $this->case($tenant, $company, $assignment, $at);
        $policy = $case['policy'];
        $scope = [$tenant, $company, $assignment['learner_id']];
        $counts = ['opened' => 0, 'closed' => $this->store->execute(
            "UPDATE qualification_tasks SET state='closed',finished_at=? WHERE tenant_id=? AND company_id=? AND learner_id=?
             AND state='open' AND policy_id<>?", [$at, ...$scope, $policy['id'] ?? 0],
        ), 'completed' => 0];
        if ($policy === null || $case['status'] === 'exempt') {
            return $counts;
        }
        $scope[] = $policy['id'];
        $credential = $case['credential'];
        $open = $this->store->all("SELECT id,kind,prior_credential_id FROM qualification_tasks
            WHERE tenant_id=? AND company_id=? AND learner_id=? AND policy_id=? AND state='open' ORDER BY id", $scope);
        foreach ($open as $task) {
            if ($this->canComplete($case, $task)) {
                $counts['completed'] += $this->store->execute("UPDATE qualification_tasks
                    SET state='completed',completed_credential_id=?,finished_at=? WHERE id=?", [$credential['id'], $at, $task['id']]);
            }
        }
        if (!in_array($case['status'], ['expiring', 'missing'], true)) {
            return $counts;
        }
        $kind = $credential === null ? 'initial' : 'retraining';
        $key = $credential === null ? 'event-' . $assignment['id'] : 'award-' . $credential['id'];
        $base = max($assignment['effective_on'], $policy['effective_on']) . ' 00:00:00.000000';
        $due = $credential['expires_at'] ?? QualificationEvidence::plusDays(max($base, $credential['revoked_at'] ?? $base), $policy['training_days']);
        $date = substr($due, 0, 10);
        $cycle = $this->store->one('SELECT id,state FROM qualification_tasks WHERE tenant_id=? AND company_id=? AND learner_id=? AND policy_id=? AND cycle_key=?',
            [...$scope, $key]);
        if ($cycle === null) {
            if ($kind === 'initial' && array_filter($open, fn ($task) => $task['kind'] === 'initial')) {
                return $counts;
            }
            $this->store->insert('INSERT INTO qualification_tasks
                (tenant_id,company_id,learner_id,policy_id,role_event_id,cycle_key,kind,prior_credential_id,due_on,opened_at)
                VALUES (?,?,?,?,?,?,?,?,?,?)', [...$scope, $assignment['id'], $key, $kind, $credential['id'] ?? null, $date, $at]);
            $counts['opened']++;
        } elseif ($cycle['state'] === 'closed') {
            $this->store->execute("UPDATE qualification_tasks SET state='open',role_event_id=?,finished_at=NULL WHERE id=?",
                [$assignment['id'], $cycle['id']]);
            $counts['opened']++;
        }
        return $counts;
    }

    private function canComplete(array $case, array $task): bool
    {
        $credential = $case['credential'];
        return in_array($case['status'], ['valid', 'expiring'], true) &&
            ($task['kind'] === 'initial' ||
                ($credential['rubric_id'] === $case['policy']['rubric_id'] && $credential['id'] !== $task['prior_credential_id']));
    }

    private function clock(): string
    {
        return $this->store->one('SELECT UTC_TIMESTAMP(6) AS utc_now')['utc_now'];
    }

    private static function page(array $rows, string $key = 'id'): array
    {
        return ['items' => array_slice($rows, 0, 50), 'next_after' => count($rows) > 50 ? $rows[49][$key] : null];
    }

    private static function queryId(mixed $value, string $field): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return Input::integer([$field => $id], $field, 1);
    }
}
