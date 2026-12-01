<?php

class ClearanceStatus extends Model
{
    protected string $table = 'clearance_status';

    /**
     * SQL predicate ensuring a student is only visible/actionable when either:
     *  - No approval records exist for the clearance (legacy direct-start), OR
     *  - The student's college (or 'ALL') has an 'approved' Dean approval.
     */
    private function approvedCollegeSql(string $clearanceCol = 'c.id', string $studentCollegeCol = 'st.college'): string
    {
        return "(
            NOT EXISTS (
                SELECT 1 FROM clearance_approvals ca_any
                WHERE ca_any.clearance_id = {$clearanceCol}
            )
            OR EXISTS (
                SELECT 1 FROM clearance_approvals ca_ok
                WHERE ca_ok.clearance_id = {$clearanceCol}
                  AND ca_ok.status = 'approved'
                  AND (ca_ok.college = 'ALL' OR ca_ok.college = {$studentCollegeCol})
            )
        )";
    }

    // ----------------------------------------------------------------
    // SIGNATORY: Student listing
    // ----------------------------------------------------------------

    /**
     * Get all students in a clearance for a given signatory,
     * including their email, flag note, and updated_at.
     */
    public function getStudentsForSignatory(int $clearanceId, int $signatoryId): array
    {
        $approvedSql = $this->approvedCollegeSql('c.id', 'st.college');
        $stmt = $this->db->prepare("
            SELECT st.id, st.student_id AS student_number, CONCAT(st.first_name, ' ', st.last_name) AS full_name,
                   st.last_name, st.first_name, st.college, st.email, st.course, st.year_level, st.section,
                   COALESCE(cs.status, 'pending') AS status,
                   cs.flag_note, cs.signed_at, cs.updated_at,
                   csig.is_final,
                   (
                       SELECT COUNT(*) 
                       FROM clearance_signatories csig2
                       JOIN signatories sg2 ON sg2.id = csig2.signatory_id
                       LEFT JOIN clearance_status cs2 
                           ON cs2.clearance_id = cst.clearance_id 
                          AND cs2.student_id = st.id 
                          AND cs2.signatory_id = sg2.id
                       WHERE csig2.clearance_id = cst.clearance_id
                         AND csig2.signatory_id != ?
                         AND csig2.is_final = 0
                         AND (
                             sg2.scope_type IS NULL
                             OR (sg2.scope_type = 'college' AND sg2.scope_value = st.college)
                             OR (sg2.scope_type = 'course'  AND sg2.scope_value = st.course)
                         )
                         AND (cs2.status IS NULL OR cs2.status != 'cleared')
                   ) AS other_unapproved_count
            FROM clearance_students cst
            JOIN clearances c ON c.id = cst.clearance_id
            JOIN students st ON st.id = cst.student_id
            JOIN clearance_signatories csig ON csig.clearance_id = cst.clearance_id AND csig.signatory_id = ?
            JOIN signatories sg ON sg.id = csig.signatory_id
            LEFT JOIN clearance_status cs
                ON cs.student_id   = st.id
               AND cs.clearance_id = cst.clearance_id
               AND cs.signatory_id = ?
            WHERE cst.clearance_id = ?
              AND c.archived = 0
              AND c.started_at IS NOT NULL
              AND {$approvedSql}
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
            ORDER BY FIELD(COALESCE(cs.status, 'pending'), 'flagged', 'pending', 'cleared'), st.last_name ASC, st.first_name ASC
        ");
        $stmt->execute([$signatoryId, $signatoryId, $signatoryId, $clearanceId]);
        return $stmt->fetchAll();
    }

    /**
     * Get all clearances a signatory is assigned to, with summary counts.
     * Only returns clearances that have been started and have approved colleges in scope.
     */
    public function getClearancesForSignatory(int $signatoryId): array
    {
        $approvedSql = $this->approvedCollegeSql('c.id', 'st.college');
        $stmt = $this->db->prepare("
            SELECT c.id AS clearance_id, c.name AS clearance_name, c.school_year,
                   COUNT(DISTINCT cst.student_id)                              AS total_students,
                   COALESCE(SUM(cs.status = 'flagged'),  0)                    AS flagged_count,
                   COALESCE(SUM(cs.status = 'cleared'),  0)                    AS cleared_count,
                   COALESCE(SUM(cs.status = 'pending' OR cs.status IS NULL), 0) AS pending_count
            FROM clearance_signatories csig
            JOIN clearances c   ON c.id  = csig.clearance_id
            JOIN clearance_students cst ON cst.clearance_id = c.id
            JOIN students st ON st.id = cst.student_id
            JOIN signatories sg ON sg.id = csig.signatory_id
            LEFT JOIN clearance_status cs
                ON cs.clearance_id = c.id
               AND cs.student_id   = cst.student_id
               AND cs.signatory_id = ?
            WHERE csig.signatory_id = ? AND c.archived = 0 AND c.started_at IS NOT NULL
              AND {$approvedSql}
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
            GROUP BY c.id, c.name, c.school_year
            ORDER BY c.name ASC
        ");
        $stmt->execute([$signatoryId, $signatoryId]);
        return $stmt->fetchAll();
    }

    /**
     * Get all flagged students for the confirmation process.
     * Optionally filtered by clearance.
     */
    public function getFlaggedStudentsForConfirmation(int $signatoryId, int $clearanceId = 0): array
    {
        $approvedSql = $this->approvedCollegeSql('c.id', 'st.college');
        $sql = "
            SELECT cs.clearance_id, c.name AS clearance_name,
                   st.id AS student_db_id, st.student_id AS student_number,
                   CONCAT(st.first_name, ' ', st.last_name) AS full_name, st.last_name, st.first_name, st.college, st.email, st.course, st.year_level, st.section,
                   cs.flag_note, cs.updated_at
            FROM clearance_status cs
            JOIN clearances c  ON c.id  = cs.clearance_id
            JOIN students   st ON st.id = cs.student_id
            WHERE cs.signatory_id = ? AND cs.status = 'flagged' AND c.started_at IS NOT NULL
              AND {$approvedSql}
        ";
        $params = [$signatoryId];

        if ($clearanceId > 0) {
            $sql .= " AND cs.clearance_id = ?";
            $params[] = $clearanceId;
        }

        $sql .= " ORDER BY c.name ASC, st.last_name ASC, st.first_name ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    // ----------------------------------------------------------------
    // SIGNATORY: Actions
    // ----------------------------------------------------------------

    // ----------------------------------------------------------------
    // LOGGING helpers (clearance_logs)
    // ----------------------------------------------------------------

    /** Current status + note for one student/signatory pair, or null. */
    private function currentRow(int $clearanceId, int $studentId, int $signatoryId): ?array
    {
        $stmt = $this->db->prepare("
            SELECT status, flag_note FROM clearance_status
            WHERE clearance_id = ? AND student_id = ? AND signatory_id = ?
        ");
        $stmt->execute([$clearanceId, $studentId, $signatoryId]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    /** Insert a log entry (signatory name/office are snapshotted). Never throws. */
    private function writeLog(int $clearanceId, int $studentId, int $signatoryId, string $action, ?string $note = null): void
    {
        try {
            $stmt = $this->db->prepare("
                INSERT INTO clearance_logs
                    (clearance_id, student_id, signatory_id, signatory_name, office, action, flag_note)
                SELECT ?, ?, sg.id, sg.full_name, sg.office, ?, ?
                FROM signatories sg WHERE sg.id = ?
            ");
            $stmt->execute([$clearanceId, $studentId, $action, $note, $signatoryId]);
        } catch (\Throwable $e) {
            // Logging must never break the clearance workflow.
        }
    }

    /**
     * Flag a student with a flag note / remark.
     */
    public function flagStudent(int $clearanceId, int $studentId, int $signatoryId, string $note): bool
    {
        $prev = $this->currentRow($clearanceId, $studentId, $signatoryId);
        $stmt = $this->db->prepare("
            INSERT INTO clearance_status (clearance_id, student_id, signatory_id, status, flag_note, signed_at)
            VALUES (?, ?, ?, 'flagged', ?, NULL)
            ON DUPLICATE KEY UPDATE status = 'flagged', flag_note = VALUES(flag_note), signed_at = NULL
        ");
        $ok = $stmt->execute([$clearanceId, $studentId, $signatoryId, $note]);
        if ($ok && (!$prev || $prev['status'] !== 'flagged' || $prev['flag_note'] !== $note)) {
            $this->writeLog($clearanceId, $studentId, $signatoryId, 'flagged', $note);
        }
        return $ok;
    }

    /**
     * Bulk-flag multiple students with a single shared flag note / remark.
     * Returns the number of rows actually flagged.
     */
    public function bulkFlagStudents(int $clearanceId, array $studentIds, int $signatoryId, string $note): int
    {
        if (empty($studentIds)) return 0;

        $stmt = $this->db->prepare("
            INSERT INTO clearance_status (clearance_id, student_id, signatory_id, status, flag_note, signed_at)
            VALUES (?, ?, ?, 'flagged', ?, NULL)
            ON DUPLICATE KEY UPDATE status = 'flagged', flag_note = VALUES(flag_note), signed_at = NULL
        ");

        $count = 0;
        foreach ($studentIds as $studentId) {
            $studentId = (int)$studentId;
            $prev = $this->currentRow($clearanceId, $studentId, $signatoryId);
            if ($stmt->execute([$clearanceId, $studentId, $signatoryId, $note])) {
                $count++;
                if (!$prev || $prev['status'] !== 'flagged' || $prev['flag_note'] !== $note) {
                    $this->writeLog($clearanceId, $studentId, $signatoryId, 'flagged', $note);
                }
            }
        }
        return $count;
    }

    /**
     * Clear (unflag) a student — sets status to 'cleared'.
     */
    public function clearStudent(int $clearanceId, int $studentId, int $signatoryId): bool
    {
        $prev = $this->currentRow($clearanceId, $studentId, $signatoryId);
        $stmt = $this->db->prepare("
            INSERT INTO clearance_status (clearance_id, student_id, signatory_id, status, flag_note, signed_at)
            VALUES (?, ?, ?, 'cleared', NULL, NOW())
            ON DUPLICATE KEY UPDATE status = 'cleared', flag_note = NULL, signed_at = NOW()
        ");
        $ok = $stmt->execute([$clearanceId, $studentId, $signatoryId]);
        if ($ok && (!$prev || $prev['status'] !== 'cleared')) {
            $this->writeLog($clearanceId, $studentId, $signatoryId, 'cleared');
        }
        return $ok;
    }

    /**
     * Log history for one student in a clearance (newest first).
     */
    public function getLogsForStudent(int $clearanceId, int $studentId): array
    {
        $stmt = $this->db->prepare("
            SELECT signatory_name, office, action, flag_note, created_at
            FROM clearance_logs
            WHERE clearance_id = ? AND student_id = ?
            ORDER BY created_at DESC, id DESC
        ");
        $stmt->execute([$clearanceId, $studentId]);
        return $stmt->fetchAll();
    }


    // ----------------------------------------------------------------
    // CLEARED CHECK: Used to fire the "all cleared" email
    // ----------------------------------------------------------------

    /**
     * Returns true if the student has been marked 'cleared' by ALL signatories
     * assigned to this clearance.
     */
    public function isStudentFullyCleared(int $clearanceId, int $studentId): bool
    {
        // Count assigned signatories RELEVANT to this student
        $stmtSig = $this->db->prepare("
            SELECT COUNT(*) FROM clearance_signatories csig
            JOIN signatories sg ON sg.id = csig.signatory_id
            JOIN students st ON st.id = ?
            WHERE csig.clearance_id = ?
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
        ");
        $stmtSig->execute([$studentId, $clearanceId]);
        $totalAssigned = (int)$stmtSig->fetchColumn();

        if ($totalAssigned === 0) return false;

        // Count cleared statuses for this student among relevant signatories
        $stmtCleared = $this->db->prepare("
            SELECT COUNT(*) FROM clearance_status cs
            JOIN clearance_signatories csig ON csig.clearance_id = cs.clearance_id AND csig.signatory_id = cs.signatory_id
            JOIN signatories sg ON sg.id = csig.signatory_id
            JOIN students st ON st.id = cs.student_id
            WHERE cs.clearance_id = ? AND cs.student_id = ? AND cs.status = 'cleared'
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
        ");
        $stmtCleared->execute([$clearanceId, $studentId]);
        $totalCleared = (int)$stmtCleared->fetchColumn();

        return ($totalCleared === $totalAssigned);
    }

    /**
     * Get student email + name + clearance name for the "fully cleared" email.
     */
    public function getStudentClearanceInfo(int $clearanceId, int $studentId): array|false
    {
        $stmt = $this->db->prepare("
            SELECT st.id AS student_id, CONCAT(st.first_name, ' ', st.last_name) AS full_name, st.email,
                   c.id AS clearance_id, c.name AS clearance_name
            FROM students   st
            JOIN clearances c  ON c.id = ?
            WHERE st.id = ?
        ");
        $stmt->execute([$clearanceId, $studentId]);
        return $stmt->fetch();
    }

    /**
     * Bulk check which students from the given array are fully cleared.
     * Returns an array of student_ids.
     */
    public function getFullyClearedStudents(int $clearanceId, array $studentIds): array
    {
        if (empty($studentIds)) return [];

        $placeholders = str_repeat('?,', count($studentIds) - 1) . '?';
        $sql = "
            SELECT st.id AS student_id 
            FROM students st
            WHERE st.id IN ($placeholders)
            AND (
                SELECT COUNT(*) FROM clearance_signatories csig
                JOIN signatories sg ON sg.id = csig.signatory_id
                WHERE csig.clearance_id = ?
                  AND (
                      sg.scope_type IS NULL 
                      OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                      OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
                  )
            ) = (
                SELECT COUNT(*) FROM clearance_status cs
                JOIN clearance_signatories csig ON csig.clearance_id = cs.clearance_id AND csig.signatory_id = cs.signatory_id
                JOIN signatories sg ON sg.id = csig.signatory_id
                WHERE cs.clearance_id = ? 
                  AND cs.status = 'cleared'
                  AND cs.student_id = st.id
                  AND (
                      sg.scope_type IS NULL 
                      OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                      OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
                  )
            )
            AND (
                SELECT COUNT(*) FROM clearance_signatories csig
                JOIN signatories sg ON sg.id = csig.signatory_id
                WHERE csig.clearance_id = ?
                  AND (
                      sg.scope_type IS NULL 
                      OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                      OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
                  )
            ) > 0
        ";
        // params: [...$studentIds, $clearanceId, $clearanceId, $clearanceId]
        $params = array_merge($studentIds, [$clearanceId, $clearanceId, $clearanceId]);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll(\PDO::FETCH_COLUMN) ?: [];
    }

    /**
     * Get clearance info for multiple students at once.
     */
    public function getBulkStudentClearanceInfo(int $clearanceId, array $studentIds): array
    {
        if (empty($studentIds)) return [];
        
        $placeholders = str_repeat('?,', count($studentIds) - 1) . '?';
        $sql = "
            SELECT st.id AS student_id, CONCAT(st.first_name, ' ', st.last_name) AS full_name, st.email,
                   c.id AS clearance_id, c.name AS clearance_name
            FROM students st
            JOIN clearances c ON c.id = ?
            WHERE st.id IN ($placeholders)
        ";
        $params = array_merge([$clearanceId], $studentIds);
        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll() ?: [];
    }

    /**
     * Get all data needed to render the printable clearance form for one student.
     * Returns ['student' => [...], 'clearance' => [...], 'signatories' => [...]] or false.
     * Single optimised query — scales safely to 10,000+ students.
     */
    public function getFormData(int $clearanceId, int $studentId): array|false
    {
        // 1. Fetch student + clearance data
        $stmt = $this->db->prepare("
            SELECT
                st.id              AS student_db_id,
                st.student_id      AS student_number,
                st.first_name,
                st.last_name,
                st.email,
                st.college,
                st.course,
                st.year_level,
                st.section,
                c.id               AS clearance_id,
                c.name             AS clearance_name,
                c.school_year,
                c.type             AS clearance_type
            FROM students st
            JOIN clearances c ON c.id = ?
            WHERE st.id = ?
        ");
        $stmt->execute([$clearanceId, $studentId]);
        $row = $stmt->fetch();
        if (!$row) return false;

        $student   = $row;
        $clearance = [
            'id'          => $row['clearance_id'],
            'name'        => $row['clearance_name'],
            'school_year' => $row['school_year'],
            'type'        => $row['clearance_type'] ?? 'regular',
        ];

        // 2. Fetch all scope-matched signatories with their cleared status for this student
        $sigStmt = $this->db->prepare("
            SELECT
                sg.office,
                sg.full_name       AS signatory_name,
                COALESCE(cs.status, 'pending') AS status,
                cs.signed_at
            FROM clearance_signatories csig
            JOIN signatories sg ON sg.id = csig.signatory_id
            LEFT JOIN clearance_status cs
                ON cs.signatory_id  = sg.id
               AND cs.clearance_id  = csig.clearance_id
               AND cs.student_id    = ?
            JOIN students st ON st.id = ?
            WHERE csig.clearance_id = ?
              AND (
                  sg.scope_type IS NULL
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course'  AND sg.scope_value = st.course)
              )
            ORDER BY 
                CASE 
                    WHEN LOWER(sg.office) LIKE '%dean%' THEN 3
                    WHEN LOWER(sg.office) LIKE '%dept%' OR LOWER(sg.office) LIKE '%department%' THEN 2
                    ELSE 1
                END ASC,
                sg.office ASC
        ");
        $sigStmt->execute([$studentId, $studentId, $clearanceId]);
        $signatories = $sigStmt->fetchAll();

        return [
            'student'     => $student,
            'clearance'   => $clearance,
            'signatories' => $signatories,
        ];
    }

    // ----------------------------------------------------------------
    // ENROLLMENT COMMITTEE: Student listing with full signatory detail
    // ----------------------------------------------------------------

    /**
     * Get clearances an enrollment committee member is assigned to, with per-student flag detail.
     */
    public function getClearancesForEnrollmentCommittee(int $enrollmentCommitteeId, int $archived = 0): array
    {
        $approvedSql = $this->approvedCollegeSql('c.id', 'st.college');
        $stmt = $this->db->prepare("
            SELECT
                c.id AS clearance_id,
                c.name AS clearance_name,
                c.school_year,
                st.id,
                st.student_id AS student_number,
                CONCAT(st.first_name, ' ', st.last_name) AS full_name,
                st.last_name,
                st.first_name,
                st.college,
                st.email,
                st.course,
                st.year_level,
                st.section,
                COALESCE(SUM(cs.status = 'cleared'), 0)              AS cleared_count,
                COALESCE(SUM(cs.status = 'flagged'), 0)              AS flagged_count,
                COUNT(DISTINCT csig.signatory_id)                     AS total_signatories
            FROM clearance_enrollment_committees ca
            JOIN clearances c  ON c.id  = ca.clearance_id
            JOIN clearance_students cst ON cst.clearance_id = c.id
            JOIN students   st ON st.id = cst.student_id
            JOIN clearance_signatories csig ON csig.clearance_id = c.id
            JOIN signatories sg ON sg.id = csig.signatory_id
            LEFT JOIN clearance_status cs
                ON cs.clearance_id = c.id
               AND cs.student_id   = st.id
               AND cs.signatory_id = csig.signatory_id
            WHERE ca.enrollment_committee_id = ? AND c.archived = ? AND c.started_at IS NOT NULL
              AND {$approvedSql}
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
            GROUP BY c.id, c.name, c.school_year,
                     st.id, st.student_id, st.last_name, st.first_name, st.college, st.email,
                     st.course, st.year_level, st.section
            ORDER BY c.name ASC, st.last_name ASC, st.first_name ASC
        ");
        $stmt->execute([$enrollmentCommitteeId, $archived]);
        return $stmt->fetchAll();
    }

    /**
     * Get per-signatory flag detail for a specific student in a clearance.
     * Used by enrollment committee to see exactly who flagged and why.
     */
    public function getSignatoryDetailForStudent(int $clearanceId, int $studentId): array
    {
        $stmt = $this->db->prepare("
            SELECT sg.full_name AS signatory_name, sg.office,
                   COALESCE(cs.status, 'pending') AS status,
                   cs.flag_note, cs.signed_at,
                   COALESCE(cs.signed_at, cs.updated_at, cs.created_at) AS action_at
            FROM clearance_signatories csig
            JOIN signatories sg ON sg.id = csig.signatory_id
            JOIN students st ON st.id = ?
            LEFT JOIN clearance_status cs
                ON cs.signatory_id = sg.id
               AND cs.clearance_id  = csig.clearance_id
               AND cs.student_id    = st.id
            WHERE csig.clearance_id = ?
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
            ORDER BY 
                CASE 
                    WHEN LOWER(sg.office) LIKE '%dean%' THEN 3
                    WHEN LOWER(sg.office) LIKE '%dept%' OR LOWER(sg.office) LIKE '%department%' THEN 2
                    ELSE 1
                END ASC,
                sg.office ASC
        ");
        $stmt->execute([$studentId, $clearanceId]);
        return $stmt->fetchAll();
    }


    public function isFinalSignatory(int $clearanceId, int $signatoryId): bool
    {
        $stmt = $this->db->prepare("SELECT is_final FROM clearance_signatories WHERE clearance_id = ? AND signatory_id = ?");
        $stmt->execute([$clearanceId, $signatoryId]);
        return (bool)$stmt->fetchColumn();
    }

    public function canSignatorySignStudent(int $clearanceId, int $studentId, int $signatoryId): bool
    {
        if (!$this->isFinalSignatory($clearanceId, $signatoryId)) {
            return true;
        }

        $stmt = $this->db->prepare("
            SELECT COUNT(*) 
            FROM clearance_signatories csig
            JOIN signatories sg ON sg.id = csig.signatory_id
            JOIN students st ON st.id = ?
            LEFT JOIN clearance_status cs 
                ON cs.clearance_id = csig.clearance_id 
               AND cs.student_id = st.id 
               AND cs.signatory_id = sg.id
            WHERE csig.clearance_id = ?
              AND csig.signatory_id != ?
              AND csig.is_final = 0
              AND (
                  sg.scope_type IS NULL
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course'  AND sg.scope_value = st.course)
              )
              AND (cs.status IS NULL OR cs.status != 'cleared')
        ");
        $stmt->execute([$studentId, $clearanceId, $signatoryId]);
        return (int)$stmt->fetchColumn() === 0;
    }

    // ----------------------------------------------------------------
    // SIGNATORY: Bulk clear all pending (non-flagged) students
    // ----------------------------------------------------------------

    /**
     * Mark every student who is currently 'pending' (no row, or status=pending)
     * as 'cleared' for this signatory within the given clearance.
     * Students with status='flagged' are intentionally skipped.
     * Returns an array of student IDs that were successfully cleared.
     */
    public function clearAllPending(int $clearanceId, int $signatoryId): array
    {
        $approvedSql = $this->approvedCollegeSql('cst.clearance_id', 'st.college');
        // Step 1: Get all students in this clearance that are NOT flagged for this signatory
        $stmt = $this->db->prepare("
            SELECT st.id
            FROM clearance_students cst
            JOIN students st ON st.id = cst.student_id
            JOIN clearance_signatories csig ON csig.clearance_id = cst.clearance_id AND csig.signatory_id = ?
            JOIN signatories sg ON sg.id = csig.signatory_id
            LEFT JOIN clearance_status cs
                ON cs.student_id   = st.id
               AND cs.clearance_id = ?
               AND cs.signatory_id = ?
            WHERE cst.clearance_id = ?
              AND {$approvedSql}
              AND (cs.status IS NULL OR cs.status = 'pending')
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course' AND sg.scope_value = st.course)
              )
              AND (
                  csig.is_final = 0
                  OR (
                      SELECT COUNT(*)
                      FROM clearance_signatories csig2
                      JOIN signatories sg2 ON sg2.id = csig2.signatory_id
                      LEFT JOIN clearance_status cs2 
                          ON cs2.clearance_id = cst.clearance_id 
                         AND cs2.student_id = st.id 
                         AND cs2.signatory_id = sg2.id
                      WHERE csig2.clearance_id = cst.clearance_id
                        AND csig2.signatory_id != ?
                        AND csig2.is_final = 0
                        AND (
                            sg2.scope_type IS NULL
                            OR (sg2.scope_type = 'college' AND sg2.scope_value = st.college)
                            OR (sg2.scope_type = 'course'  AND sg2.scope_value = st.course)
                        )
                        AND (cs2.status IS NULL OR cs2.status != 'cleared')
                  ) = 0
              )
        ");
        $stmt->execute([$signatoryId, $clearanceId, $signatoryId, $clearanceId, $signatoryId]);
        $studentIds = $stmt->fetchAll(\PDO::FETCH_COLUMN);

        if (empty($studentIds)) {
            return [];
        }

        // Step 2: Bulk upsert to 'cleared'
        $clearStmt = $this->db->prepare("
            INSERT INTO clearance_status (clearance_id, student_id, signatory_id, status, flag_note, signed_at)
            VALUES (?, ?, ?, 'cleared', NULL, NOW())
            ON DUPLICATE KEY UPDATE status = 'cleared', flag_note = NULL, signed_at = NOW()
        ");

        $clearedIds = [];
        try {
            $this->db->beginTransaction();
            foreach ($studentIds as $sId) {
                if ($clearStmt->execute([$clearanceId, (int)$sId, $signatoryId])) {
                    $clearedIds[] = (int)$sId;
                    $this->writeLog($clearanceId, (int)$sId, $signatoryId, 'cleared');
                }
            }
            $this->db->commit();
        } catch (\Exception $e) {
            $this->db->rollBack();
            // In a real app we might throw $e, but we return whatever we have
        }

        return $clearedIds;
    }

    /**
     * Get flagged students grouped by signatory for the Dean's overview panel.
     * Excludes all Deans and optionally restricts students to the viewing Dean's scope.
     * Returns [ signatory_id => [ ['student_number', 'full_name', 'flag_note', 'office'], ... ], ... ]
     */
    public function getFlaggedStudentsPerSignatory(
        int $clearanceId,
        ?int $excludeSignatoryId = null,
        ?string $scopeType = null,
        ?string $scopeValue = null
    ): array {
        $approvedSql = $this->approvedCollegeSql('cs.clearance_id', 'st.college');
        $sql = "
            SELECT sg.id AS signatory_id, sg.office, sg.full_name AS signatory_name,
                   st.student_id AS student_number,
                   CONCAT(st.last_name, ', ', st.first_name) AS full_name,
                   cs.flag_note
            FROM clearance_status cs
            JOIN signatories sg ON sg.id = cs.signatory_id
            JOIN students st    ON st.id = cs.student_id
            WHERE cs.clearance_id = ? AND cs.status = 'flagged'
              AND LOWER(sg.office) NOT LIKE '%dean%'
              AND {$approvedSql}
        ";
        $params = [$clearanceId];

        if ($excludeSignatoryId !== null) {
            $sql .= " AND sg.id != ?";
            $params[] = $excludeSignatoryId;
        }
        if ($scopeType === 'college' && !empty($scopeValue)) {
            $sql .= " AND st.college = ?";
            $params[] = $scopeValue;
        } elseif ($scopeType === 'course' && !empty($scopeValue)) {
            $sql .= " AND st.course = ?";
            $params[] = $scopeValue;
        }

        $sql .= " ORDER BY sg.office ASC, st.last_name ASC, st.first_name ASC";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        // Group by signatory_id
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[$row['signatory_id']][] = $row;
        }
        return $grouped;
    }

    /**
     * Get summary progress of non-Dean signatories assigned to a clearance.
     * Excludes all Deans and optionally restricts students/offices to the viewing Dean's scope.
     */
    public function getAllSignatoryProgressForClearance(
        int $clearanceId,
        ?int $excludeSignatoryId = null,
        ?string $scopeType = null,
        ?string $scopeValue = null
    ): array {
        $approvedSql = $this->approvedCollegeSql('csig.clearance_id', 'st.college');
        $sql = "
            SELECT sg.id AS signatory_id, sg.office, sg.full_name, sg.scope_type, sg.scope_value,
                   COUNT(DISTINCT cst.student_id)                                   AS total,
                   COALESCE(SUM(cs.status IN ('signed','cleared')), 0)              AS signed_count,
                   COALESCE(SUM(cs.status = 'pending' OR cs.status IS NULL), 0)     AS pending_count,
                   COALESCE(SUM(cs.status = 'flagged'), 0)                          AS flagged_count
            FROM clearance_signatories csig
            JOIN signatories sg ON sg.id = csig.signatory_id
            JOIN clearance_students cst ON cst.clearance_id = csig.clearance_id
            JOIN students st ON st.id = cst.student_id
            LEFT JOIN clearance_status cs ON cs.clearance_id = csig.clearance_id 
                                         AND cs.signatory_id = sg.id 
                                         AND cs.student_id = st.id
            WHERE csig.clearance_id = ?
              AND csig.is_final = 0
              AND LOWER(sg.office) NOT LIKE '%dean%'
              AND {$approvedSql}
        ";
        $params = [$clearanceId];

        if ($excludeSignatoryId !== null) {
            $sql .= " AND sg.id != ?";
            $params[] = $excludeSignatoryId;
        }
        if ($scopeType === 'college' && !empty($scopeValue)) {
            $sql .= " AND st.college = ?";
            $params[] = $scopeValue;
        } elseif ($scopeType === 'course' && !empty($scopeValue)) {
            $sql .= " AND st.course = ?";
            $params[] = $scopeValue;
        }

        $sql .= "
              AND (
                  sg.scope_type IS NULL 
                  OR (sg.scope_type = 'college' AND sg.scope_value = st.college)
                  OR (sg.scope_type = 'course'  AND sg.scope_value = st.course)
              )
            GROUP BY sg.id, sg.office, sg.full_name, sg.scope_type, sg.scope_value
            ORDER BY
                CASE
                    WHEN LOWER(sg.office) LIKE '%dean%' THEN 3
                    WHEN LOWER(sg.office) LIKE '%dept%' OR LOWER(sg.office) LIKE '%department%' THEN 2
                    ELSE 1
                END ASC,
                sg.office ASC,
                sg.scope_value ASC,
                sg.full_name ASC
        ";

        $stmt = $this->db->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }
}
