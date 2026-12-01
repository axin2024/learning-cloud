<?php
declare(strict_types=1);

namespace LearningCloud;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

final readonly class QualificationEvidence
{
    public function __construct(private Store $store)
    {
    }

    public function status(int $tenant, int $learner, array $policy, string $at): array
    {
        $accepted = $policy['accepted_rubrics'];
        $placeholders = implode(',', array_fill(0, count($accepted), '?'));
        $awards = $this->store->all(
            "SELECT k.id,k.case_id,s.id AS submission_id,s.rubric_id,r.revision AS rubric_revision,r.title AS qualification,
                    k.issued_at,k.expires_at,IF(k.revoked_at<=?,k.revoked_at,NULL) AS revoked_at,
                    k.expires_at<=? AS expired
             FROM practicum_assignments a JOIN competency_credentials k ON k.tenant_id=a.tenant_id AND k.assignment_id=a.id
             JOIN practicum_review_cases c ON c.tenant_id=k.tenant_id AND c.id=k.case_id
             JOIN practicum_submissions s ON s.tenant_id=c.tenant_id AND s.id=c.submission_id
             JOIN rubric_revisions r ON r.tenant_id=s.tenant_id AND r.id=s.rubric_id
             WHERE a.tenant_id=? AND a.learner_id=? AND k.issued_at<=? AND s.rubric_id IN ($placeholders)
               AND NOT EXISTS (SELECT 1 FROM competency_credentials n
                               WHERE n.replaces_id=k.id AND n.issued_at<=?)
             ORDER BY (s.rubric_id=?) DESC,k.issued_at DESC,k.id DESC",
            [$at, $at, $tenant, $learner, $at, ...$accepted, $at, $policy['rubric_id']],
        );
        foreach ($awards as $award) {
            if ($award['revoked_at'] === null && !$award['expired']) {
                $expires = $award['expires_at'];
                $limited = $expires !== null && $expires <= self::plusDays($at, (int) $policy['lead_days']);
                unset($award['expired']);
                $practice=WorkshopQualifications::source($this->store,$tenant,$award['id']);
                if ($practice!==null) {$award['workshop_source']=$practice;}
                return ['status' => $limited ? 'expiring' : 'valid', 'credential' => $award,
                    'reason' => $award['rubric_id'] === $policy['rubric_id'] ? 'required_version' : 'accepted_transition'];
            }
        }
        $invalid = $awards[0] ?? null;
        if ($invalid !== null) {
            unset($invalid['expired']);
        }
        return ['status' => 'missing', 'credential' => $invalid, 'reason' => $invalid === null
            ? 'no_accepted_credential' : ($invalid['revoked_at'] ? 'revoked' : 'expired')];
    }

    public function courseSteps(int $tenant, int $learner, int $path, string $at): array
    {
        return $this->store->all(
            "SELECT p.position,p.course_id,v.title,EXISTS (
               SELECT 1 FROM enrollments e JOIN cohorts c ON c.tenant_id=e.tenant_id AND c.id=e.cohort_id
               JOIN course_revisions r ON r.tenant_id=c.tenant_id AND r.id=c.revision_id
               WHERE e.tenant_id=p.tenant_id AND e.learner_id=? AND r.course_id=p.course_id
                 AND e.state='completed' AND e.closed_at<=?
             ) AS completed
             FROM path_steps p JOIN course_revisions v ON v.id=(
                SELECT n.id FROM course_revisions n WHERE n.tenant_id=p.tenant_id AND n.course_id=p.course_id
                    AND n.published_at IS NOT NULL ORDER BY n.revision DESC LIMIT 1)
             WHERE p.tenant_id=? AND p.path_id=? ORDER BY p.position", [$learner, $at, $tenant, $path],
        );
    }

    public static function plusDays(string $at, int $days): string
    {
        return (new DateTimeImmutable($at, new DateTimeZone('UTC')))
            ->add(new DateInterval('P' . $days . 'D'))->format('Y-m-d H:i:s.u');
    }
}
