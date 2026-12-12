<?php
declare(strict_types=1);

namespace App\Services;

require_once __DIR__ . '/MemberCategory.php';
require_once __DIR__ . '/IdentityCodeService.php';
require_once __DIR__ . '/PositionSyncService.php';
require_once __DIR__ . '/MemberSectionPeriodService.php';

/**
 * ════════════════════════════════════════════════════════════════
 * The ONE place a member's section changes.
 *
 * A section change is not a single column write. It has four
 * consequences, and doing only the first is what this codebase got
 * wrong before:
 *
 *   1. STATE      members.current_section / age_group
 *   2. HISTORY    close the open member_section_periods row, open a new
 *                 one — so past attendance stays with the old section and
 *                 future attendance accrues to the new one
 *   3. IDENTITY   NOTHING. The member code is permanent identity and a
 *                 section move never rewrites it. A printed ID card is
 *                 valid for years, and its QR payload is
 *                 `/member.php?code=<member_code>` — rewriting the code (or
 *                 regenerating the QR) would make every already-printed
 *                 card scan to "not found". The section LETTER (A/B/C) is a
 *                 live, derived display value: it is computed from the
 *                 current section wherever it is shown and stored nowhere.
 *   4. ARTEFACTS  NONE. Because the code never changes, the QR stays valid
 *                 and the card keeps working for its whole life.
 *
 * Must be called inside the caller's transaction.
 * ════════════════════════════════════════════════════════════════
 */
final class MemberSectionChangeService
{
    /**
     * Apply a section change to one member.
     *
     * @param string      $toSection  canonical Amharic section name, or '' / '—' to unassign
     * @param string|null $effectiveFrom Y-m-d; defaults to today
     * @return array{
     *   ok:bool,
     *   old_section:string,
     *   new_section:string,
     *   code_before:?string,
     *   code_after:?string,
     *   code_changed:bool,
     *   qr_regenerated:bool,
     *   period_written:bool,
     *   message:string
     * }
     */
    public static function apply(
        \mysqli $conn,
        int $memberId,
        string $toSection,
        ?string $effectiveFrom,
        int $actorId,
        string $source = 'manual',
        ?string $reason = null
    ): array {
        $result = [
            'ok' => false, 'old_section' => '', 'new_section' => '',
            'code_before' => null, 'code_after' => null, 'code_changed' => false,
            'qr_regenerated' => false, 'period_written' => false, 'message' => '',
        ];
        if ($memberId <= 0) {
            $result['message'] = 'Invalid member.';
            return $result;
        }

        // ── pre-image ─────────────────────────────────────────
        $stmt = $conn->prepare(
            'SELECT id, member_code, full_name_am, current_section, age_group, member_type, is_teacher
             FROM members WHERE id = ? AND status = \'active\' LIMIT 1'
        );
        if (!$stmt) {
            $result['message'] = 'Could not read the member.';
            return $result;
        }
        $stmt->bind_param('i', $memberId);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        if (!$row) {
            $result['message'] = 'Member not found or not active.';
            return $result;
        }

        $oldSection = MemberCategory::canonicalizeSection(
            (string)($row['current_section'] ?? ''),
            (string)($row['age_group'] ?? '')
        );
        $result['old_section'] = $oldSection;
        $result['code_before'] = $row['member_code'] !== null ? (string)$row['member_code'] : null;

        $unassign = ($toSection === '' || $toSection === '—');
        $newSection = $unassign ? '' : (MemberCategory::normalizeSectionAm($toSection) ?? '');
        $newGroup = $unassign ? null : MemberCategory::ageGroupForSectionAm($newSection);

        if (!$unassign && ($newSection === '' || $newGroup === null)) {
            $result['message'] = 'That is not a valid section.';
            return $result;
        }
        $result['new_section'] = $unassign ? '—' : $newSection;

        $when = $effectiveFrom !== null && preg_match('/^\d{4}-\d{2}-\d{2}$/', $effectiveFrom)
            ? $effectiveFrom
            : MemberSectionPeriodService::today();

        // ── 1. state ──────────────────────────────────────────
        // NULL, never '' — age_group is an ENUM (see MezmurSectionService).
        $secVal = $unassign ? null : $newSection;
        $grpVal = $unassign ? null : $newGroup;
        $upd = $conn->prepare('UPDATE members SET current_section = ?, age_group = ? WHERE id = ?');
        if (!$upd) {
            $result['message'] = 'Could not prepare the update.';
            return $result;
        }
        $upd->bind_param('ssi', $secVal, $grpVal, $memberId);
        $ok = $upd->execute();
        $upd->close();
        if (!$ok) {
            $result['message'] = 'Could not save the new section.';
            return $result;
        }

        // ── 2. history ────────────────────────────────────────
        $result['period_written'] = MemberSectionPeriodService::openPeriod(
            $conn, $memberId, $unassign ? '' : $newSection, $newGroup,
            $when, $actorId > 0 ? $actorId : null, $source, $reason
        );

        // ── 3. identity — deliberately unchanged ──────────────
        // The member code is permanent. It is printed on an ID card next to
        // a QR encoding it; a card lasts years, so re-lettering the code on
        // a move would invalidate every card already in a member's pocket.
        // `code_before === code_after` always; code_changed stays false so
        // callers (and the audit note) record a section change only.
        $result['code_after'] = $result['code_before'];

        // ── 4. artefacts — nothing to regenerate ──────────────
        // The QR payload embeds member_code, which did not change. Leaving
        // the tile untouched is what keeps printed cards scannable.

        $result['ok'] = true;
        $result['message'] = $unassign
            ? 'Member unassigned.'
            : 'Member moved to ' . $newSection . '.';
        return $result;
    }

    /**
     * Preview what a batch move does to member codes.
     *
     * There is nothing to change: a section move never rewrites a code, so
     * this cannot re-code anyone. It is kept (and still returns counts) so
     * the roster UI can state that positively before a large batch, rather
     * than leaving the operator to wonder whether codes are about to churn.
     *
     * @param list<int> $memberIds
     * @return array{
     *   would_recoded:int, already_correct:int, staff_skipped:int,
     *   unassigned_skipped:int, codes_unchanged:int, qr_unchanged:bool
     * }
     */
    public static function previewCodeImpact(\mysqli $conn, array $memberIds, string $toSection): array
    {
        $out = [
            'would_recoded' => 0,
            'already_correct' => 0,
            'staff_skipped' => 0,
            'unassigned_skipped' => 0,
            'codes_unchanged' => 0,
            'qr_unchanged' => true,
        ];
        $ids = [];
        foreach ($memberIds as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $ids[$id] = $id;
            }
        }
        if ($ids === [] || $toSection === '' || $toSection === '—') {
            return $out;
        }
        $ids = array_values($ids);
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $conn->prepare(
            "SELECT COUNT(*) AS c FROM members WHERE id IN ($ph) AND status = 'active'"
        );
        if (!$stmt) {
            return $out;
        }
        $types = str_repeat('i', count($ids));
        $stmt->bind_param($types, ...$ids);
        $stmt->execute();
        $row = $stmt->get_result()->fetch_assoc();
        $stmt->close();
        // Every affected member keeps its code, so every card and QR keeps
        // working. That is the whole point of not re-coding on a move.
        $out['codes_unchanged'] = (int)($row['c'] ?? 0);
        return $out;
    }
}
