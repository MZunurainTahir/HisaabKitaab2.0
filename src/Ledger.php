<?php
declare(strict_types=1);

/**
 * Ledger = all database work and business rules for HisaabKitab.
 *
 * Rules that mirror Assignment 1 (and are now enforced on the SERVER, because
 * browser-side validation can be bypassed):
 *  - money is integer paisa; split shares always add up to the bill total
 *  - equal / exact / percent / weighted-share split modes
 *  - description 3-60 chars, note <= 120, date not in the future, allowed categories/currencies
 * Every query that touches expense data is scoped by trip_id, which comes from the
 * logged-in user's session, never from the request. That is the ownership check.
 */
final class ApiException extends RuntimeException
{
    public function __construct(public readonly int $status, string $message, public readonly string $errorCode = 'error', public readonly ?string $field = null)
    {
        parent::__construct($message);
    }
}

final class Ledger
{
    public const CATEGORIES = ['Food', 'Travel', 'Stay', 'Leisure', 'Utilities', 'Shopping', 'Emergency', 'Settlement'];
    public const RATES = ['PKR' => 1, 'USD' => 280, 'AED' => 76, 'SAR' => 74.5, 'GBP' => 355, 'EUR' => 305];
    public const MODES = ['equal', 'exact', 'percent', 'shares'];
    public const MAX_MEMBERS = 25;
    public const MAX_RUPEES = 10_000_000;
    private const NAME_PATTERN = "/^[\\p{L}\\p{N}][\\p{L}\\p{N} .'()_-]{1,19}$/u";

    /* ------------------------------ Formatting ------------------------------ */

    /** "Rs 24,000.00" with Indian digit grouping, like the Assignment 1 front end. */
    public static function rs(int $paisa): string
    {
        $neg = $paisa < 0;
        $paisa = abs($paisa);
        $whole = (string) intdiv($paisa, 100);
        $frac = str_pad((string) ($paisa % 100), 2, '0', STR_PAD_LEFT);
        if (strlen($whole) > 3) {
            $last3 = substr($whole, -3);
            $rest = substr($whole, 0, -3);
            $rest = preg_replace('/\B(?=(\d{2})+(?!\d))/', ',', $rest);
            $whole = $rest . ',' . $last3;
        }
        return ($neg ? '-' : '') . 'Rs ' . $whole . '.' . $frac;
    }

    /* ------------------------------ Validation ------------------------------ */

    /** Safe text field: trimmed, length-limited, no control characters. Raw text is stored; it is encoded on output. */
    public static function cleanText(mixed $v, string $field, int $min, int $max, bool $required = true): string
    {
        if ($v === null) {
            $v = '';
        }
        if (!is_string($v)) {
            throw new ApiException(422, "$field must be text.", 'validation', $field);
        }
        $v = trim(preg_replace('/\s+/u', ' ', $v) ?? '');
        if (preg_match('/[\x00-\x1F\x7F]/u', $v)) {
            throw new ApiException(422, "$field contains invalid characters.", 'validation', $field);
        }
        $len = mb_strlen($v);
        if (($required || $v !== '') && ($len < $min || $len > $max)) {
            $msg = $min === $max ? "$field must be $min characters." : "$field must be between $min and $max characters.";
            if (!$required && $min === 0) {
                $msg = "$field must be at most $max characters.";
            }
            throw new ApiException(422, ucfirst($msg), 'validation', $field);
        }
        return $v;
    }

    /** Decimal rupees ("7800", "7800.5", "12.25") to integer paisa without floating point. */
    public static function toPaisa(mixed $v, string $field, bool $allowZero = false): int
    {
        if (is_int($v) || is_float($v)) {
            $v = rtrim(rtrim(sprintf('%.2F', $v), '0'), '.');
        }
        if (!is_string($v) || !preg_match('/^(\d{1,8})(?:\.(\d{1,2}))?$/', trim($v), $m)) {
            throw new ApiException(422, ucfirst($field) . ' must be a positive number with at most 2 decimals.', 'validation', $field);
        }
        $paisa = ((int) $m[1]) * 100 + (int) str_pad($m[2] ?? '0', 2, '0');
        if (($paisa === 0 && !$allowZero) || $paisa > self::MAX_RUPEES * 100) {
            throw new ApiException(422, ucfirst($field) . ' must be between Rs 0.01 and Rs ' . number_format(self::MAX_RUPEES) . '.', 'validation', $field);
        }
        return $paisa;
    }

    private static function weight(mixed $v, string $who): float
    {
        if (is_int($v) || is_float($v)) {
            $v = (string) $v;
        }
        if (!is_string($v) || !preg_match('/^\d{1,7}(\.\d{1,4})?$/', trim($v))) {
            throw new ApiException(422, "Please enter a valid positive number for $who.", 'validation', 'split');
        }
        return (float) $v;
    }

    public static function validMemberName(mixed $name): string
    {
        $name = self::cleanText($name, 'Member name', 2, 20);
        if (!preg_match(self::NAME_PATTERN, $name)) {
            throw new ApiException(422, "Member name may only use letters, digits, spaces and . ' ( ) _ -", 'validation', 'name');
        }
        return $name;
    }

    public static function validDate(mixed $d): string
    {
        if (!is_string($d) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $d)) {
            throw new ApiException(422, 'Please select a valid date for this expense.', 'validation', 'date');
        }
        $dt = DateTimeImmutable::createFromFormat('!Y-m-d', $d);
        $err = DateTimeImmutable::getLastErrors();
        if (!$dt || ($err && ($err['warning_count'] || $err['error_count'])) || $dt->format('Y-m-d') !== $d) {
            throw new ApiException(422, 'Please select a valid date for this expense.', 'validation', 'date');
        }
        // +1 day tolerance so a user ahead of the server's time zone is not rejected.
        if ($d > (new DateTimeImmutable('tomorrow'))->format('Y-m-d')) {
            throw new ApiException(422, 'Expense date cannot be in the future.', 'validation', 'date');
        }
        if ($d < '2000-01-01') {
            throw new ApiException(422, 'Expense date is too far in the past.', 'validation', 'date');
        }
        return $d;
    }

    /* ----------------------------- Split engine ----------------------------- */

    /** Equal split in integer paisa; remainder paisa go one-by-one to the first members. */
    public static function equalSplit(int $total, array $names): array
    {
        $n = count($names);
        $base = intdiv($total, $n);
        $rem = $total - $base * $n;
        $shares = [];
        foreach ($names as $i => $name) {
            $shares[$name] = $base + ($i < $rem ? 1 : 0);
        }
        return $shares;
    }

    /**
     * Turns the form's split inputs into per-member paisa shares. $roster is [name => id] in
     * roster order. Throws a 422 if the allocation is not valid.
     */
    public static function computeShares(string $mode, int $total, mixed $participants, mixed $values, array $roster): array
    {
        if (!in_array($mode, self::MODES, true)) {
            throw new ApiException(422, 'Unknown split mode selected.', 'validation', 'mode');
        }
        if (!is_array($participants) || !$participants) {
            throw new ApiException(422, 'Please select at least one group member to split between.', 'validation', 'split');
        }
        $byLower = [];
        foreach ($roster as $name => $_id) {
            $byLower[mb_strtolower($name)] = $name;
        }
        $chosen = [];
        foreach ($participants as $p) {
            $key = is_string($p) ? mb_strtolower($p) : '';
            if (!isset($byLower[$key])) {
                throw new ApiException(422, 'Unknown member in split.', 'validation', 'split');
            }
            $chosen[$byLower[$key]] = true;
        }
        $names = array_values(array_filter(array_keys($roster), fn($n) => isset($chosen[$n])));   // roster order

        if ($mode === 'equal') {
            return self::equalSplit($total, $names);
        }
        if (!is_array($values)) {
            throw new ApiException(422, 'Split values are missing.', 'validation', 'split');
        }
        $in = [];
        $sum = 0.0;
        foreach ($names as $n) {
            if (!array_key_exists($n, $values)) {
                throw new ApiException(422, "Please enter a valid positive number for $n.", 'validation', 'split');
            }
            $in[$n] = ($mode === 'exact') ? self::toPaisa($values[$n], $n, true) : self::weight($values[$n], $n);
            $sum += $in[$n];
        }
        $shares = [];
        if ($mode === 'exact') {
            $alloc = (int) array_sum($in);
            if ($alloc !== $total) {
                $dir = $alloc > $total ? 'over' : 'short';
                throw new ApiException(422, sprintf('Sum of exact amounts (%s) is %s by %s compared to bill total (%s).',
                    self::rs($alloc), $dir, self::rs(abs($total - $alloc)), self::rs($total)), 'validation', 'split');
            }
            return $in;
        }
        if ($mode === 'percent') {
            if (abs($sum - 100) > 0.05) {
                throw new ApiException(422, sprintf('Percentages sum to %.1f%%. They must total exactly 100%%.', $sum), 'validation', 'split');
            }
            $running = 0;
            $last = array_key_last($in);
            foreach ($in as $n => $pct) {
                if ($n === $last) {
                    $shares[$n] = $total - $running;      // last member absorbs rounding drift
                } else {
                    $shares[$n] = (int) round($total * $pct / 100);
                    $running += $shares[$n];
                }
            }
            if ($shares[$last] < 0) {
                throw new ApiException(422, 'Percentages produce a negative share.', 'validation', 'split');
            }
            return $shares;
        }
        // weighted shares
        if ($sum <= 0) {
            throw new ApiException(422, 'Total shares must be greater than zero.', 'validation', 'split');
        }
        $running = 0;
        foreach ($in as $n => $w) {
            $shares[$n] = (int) floor($total * $w / $sum);
            $running += $shares[$n];
        }
        foreach ($in as $n => $w) {
            if ($w > 0) {
                $shares[$n] += $total - $running;
                break;
            }
        }
        return $shares;
    }

    /** Validates a create/update payload. Returns the normalised record ready to store. */
    public static function parseExpense(array $in, array $roster): array
    {
        $desc = self::cleanText($in['desc'] ?? null, 'Description', 3, 60);
        $note = self::cleanText($in['note'] ?? '', 'Note', 0, 120, false);
        $cur = $in['cur'] ?? 'PKR';
        if (!is_string($cur) || !isset(self::RATES[$cur])) {
            throw new ApiException(422, 'Unsupported currency.', 'validation', 'cur');
        }
        $orig = self::toPaisa($in['amount'] ?? null, 'amount');
        $total = (int) round($orig * self::RATES[$cur]);
        $cat = $in['cat'] ?? '';
        if (!is_string($cat) || !in_array($cat, self::CATEGORIES, true) || $cat === 'Settlement') {
            throw new ApiException(422, 'Please choose a valid category.', 'validation', 'cat');
        }
        $payer = is_string($in['payer'] ?? null) ? $in['payer'] : '';
        $payerKey = null;
        foreach ($roster as $name => $_) {
            if (mb_strtolower($name) === mb_strtolower($payer)) {
                $payerKey = $name;
            }
        }
        if ($payerKey === null) {
            throw new ApiException(422, 'The payer must be a member of the group.', 'validation', 'payer');
        }
        $mode = is_string($in['mode'] ?? null) ? $in['mode'] : 'equal';
        $shares = self::computeShares($mode, $total, $in['participants'] ?? null, $in['values'] ?? null, $roster);
        return [
            'desc' => $desc, 'note' => $note, 'cur' => $cur, 'orig' => $orig, 'cents' => $total,
            'cat' => $cat, 'payer' => $payerKey, 'date' => self::validDate($in['date'] ?? null),
            'mode' => $mode, 'shares' => $shares, 'kind' => 'expense',
        ];
    }

    /* ------------------------------- Queries -------------------------------- */

    /** [name => id] in roster order for one trip. */
    public static function roster(int $trip): array
    {
        $st = db()->prepare('SELECT id, name FROM members WHERE trip_id = :t ORDER BY id');
        $st->execute([':t' => $trip]);
        $out = [];
        foreach ($st as $r) {
            $out[$r['name']] = (int) $r['id'];
        }
        return $out;
    }

    public static function log(int $trip, string $text): void
    {
        $pdo = db();
        $pdo->prepare('INSERT INTO activity_log (trip_id, message, created_at) VALUES (:t, :m, :c)')
            ->execute([':t' => $trip, ':m' => mb_substr($text, 0, 180), ':c' => time()]);
        $pdo->prepare('DELETE FROM activity_log WHERE trip_id = :t AND id NOT IN (SELECT id FROM activity_log WHERE trip_id = :t2 ORDER BY id DESC LIMIT 80)')
            ->execute([':t' => $trip, ':t2' => $trip]);
    }

    /** Whole ledger in the same shape the Assignment 1 front end used as AppState. */
    public static function state(int $trip): array
    {
        $pdo = db();
        $st = $pdo->prepare('SELECT budget_paisa, title FROM trips WHERE id = :t');
        $st->execute([':t' => $trip]);
        $tripRow = $st->fetch();

        $members = array_keys(self::roster($trip));

        $st = $pdo->prepare('SELECT e.*, m.name AS payer FROM expenses e JOIN members m ON m.id = e.payer_id
                             WHERE e.trip_id = :t AND e.deleted_at IS NULL ORDER BY e.id');
        $st->execute([':t' => $trip]);
        $rows = $st->fetchAll();

        $shares = [];
        if ($rows) {
            $sh = $pdo->prepare('SELECT s.expense_id, m.name, s.share_paisa FROM expense_shares s
                                 JOIN members m ON m.id = s.member_id JOIN expenses e ON e.id = s.expense_id
                                 WHERE e.trip_id = :t AND e.deleted_at IS NULL ORDER BY m.id');
            $sh->execute([':t' => $trip]);
            foreach ($sh as $r) {
                $shares[(int) $r['expense_id']][$r['name']] = (int) $r['share_paisa'];
            }
        }
        $expenses = array_map(fn($r) => [
            'id' => (int) $r['id'], 'desc' => $r['description'], 'cents' => (int) $r['amount_paisa'],
            'payer' => $r['payer'], 'date' => $r['expense_date'], 'cat' => $r['category'], 'mode' => $r['split_mode'],
            'shares' => (object) ($shares[(int) $r['id']] ?? []), 'kind' => $r['kind'], 'cur' => $r['currency'],
            'orig' => (int) $r['original_paisa'], 'note' => $r['note'], 'edited' => (bool) $r['edited'],
        ], $rows);

        $st = $pdo->prepare('SELECT message, created_at FROM activity_log WHERE trip_id = :t ORDER BY id DESC LIMIT 80');
        $st->execute([':t' => $trip]);
        $log = array_map(fn($r) => ['t' => (int) $r['created_at'] * 1000, 'text' => $r['message']], $st->fetchAll());

        return [
            'title' => $tripRow['title'], 'members' => $members, 'budget' => (int) $tripRow['budget_paisa'],
            'expenses' => $expenses, 'activityLog' => $log,
        ];
    }

    private static function findExpense(int $trip, int $id, bool $includeDeleted = false): array
    {
        $sql = 'SELECT e.*, m.name AS payer FROM expenses e JOIN members m ON m.id = e.payer_id WHERE e.id = :id AND e.trip_id = :t';
        if (!$includeDeleted) {
            $sql .= ' AND e.deleted_at IS NULL';
        }
        $st = db()->prepare($sql);
        $st->execute([':id' => $id, ':t' => $trip]);       // trip_id from the session: other users' rows are invisible
        $row = $st->fetch();
        if (!$row) {
            throw new ApiException(404, 'Expense not found.', 'not_found');
        }
        return $row;
    }

    private static function storeShares(int $expenseId, array $shares, array $roster): void
    {
        $ins = db()->prepare('INSERT INTO expense_shares (expense_id, member_id, share_paisa) VALUES (:e, :m, :s)');
        foreach ($shares as $name => $paisa) {
            $ins->execute([':e' => $expenseId, ':m' => $roster[$name], ':s' => $paisa]);
        }
    }

    private static function insertExpense(int $trip, array $r, array $roster): int
    {
        db()->prepare('INSERT INTO expenses (trip_id, description, amount_paisa, currency, original_paisa, payer_id, expense_date,
                       category, split_mode, kind, note, edited, created_at)
                       VALUES (:t, :d, :a, :c, :o, :p, :dt, :cat, :mode, :kind, :note, :ed, :cr)')
            ->execute([':t' => $trip, ':d' => $r['desc'], ':a' => $r['cents'], ':c' => $r['cur'], ':o' => $r['orig'],
                ':p' => $roster[$r['payer']], ':dt' => $r['date'], ':cat' => $r['cat'], ':mode' => $r['mode'],
                ':kind' => $r['kind'], ':note' => $r['note'], ':ed' => (int) ($r['edited'] ?? 0), ':cr' => time()]);
        $id = (int) db()->lastInsertId();
        self::storeShares($id, $r['shares'], $roster);
        return $id;
    }

    /* ------------------------------- Commands ------------------------------- */

    public static function createExpense(int $trip, array $in): int
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $roster = self::roster($trip);
            $r = self::parseExpense($in, $roster);
            $id = self::insertExpense($trip, $r, $roster);
            self::log($trip, sprintf('%s added “%s” (%s) split among %d members.', $r['payer'], $r['desc'], self::rs($r['cents']), count($r['shares'])));
            $pdo->commit();
            return $id;
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    public static function updateExpense(int $trip, int $id, array $in): void
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $old = self::findExpense($trip, $id);
            if ($old['kind'] !== 'expense') {
                throw new ApiException(409, 'Settlement records cannot be edited. Delete and re-record them instead.', 'conflict');
            }
            $roster = self::roster($trip);
            $r = self::parseExpense($in, $roster);
            $pdo->prepare('UPDATE expenses SET description=:d, amount_paisa=:a, currency=:c, original_paisa=:o, payer_id=:p,
                           expense_date=:dt, category=:cat, split_mode=:mode, note=:note, edited=1 WHERE id=:id AND trip_id=:t')
                ->execute([':d' => $r['desc'], ':a' => $r['cents'], ':c' => $r['cur'], ':o' => $r['orig'], ':p' => $roster[$r['payer']],
                    ':dt' => $r['date'], ':cat' => $r['cat'], ':mode' => $r['mode'], ':note' => $r['note'], ':id' => $id, ':t' => $trip]);
            $pdo->prepare('DELETE FROM expense_shares WHERE expense_id = :e')->execute([':e' => $id]);
            self::storeShares($id, $r['shares'], $roster);
            self::log($trip, sprintf('Corrected “%s”: was %s (paid by %s) ➔ now %s (paid by %s).',
                $r['desc'], self::rs((int) $old['amount_paisa']), $old['payer'], self::rs($r['cents']), $r['payer']));
            $pdo->commit();
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    public static function deleteExpense(int $trip, int $id): void
    {
        $old = self::findExpense($trip, $id);
        db()->prepare('UPDATE expenses SET deleted_at = :n WHERE id = :id AND trip_id = :t')
            ->execute([':n' => time(), ':id' => $id, ':t' => $trip]);
        self::log($trip, sprintf('Deleted “%s” (%s).', $old['description'], self::rs((int) $old['amount_paisa'])));
    }

    public static function restoreExpense(int $trip, int $id): void
    {
        $old = self::findExpense($trip, $id, true);
        db()->prepare('UPDATE expenses SET deleted_at = NULL WHERE id = :id AND trip_id = :t')->execute([':id' => $id, ':t' => $trip]);
        self::log($trip, sprintf('Restored “%s”.', $old['description']));
    }

    public static function repeatExpense(int $trip, int $id): int
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $old = self::findExpense($trip, $id);
            $roster = self::roster($trip);
            $sh = $pdo->prepare('SELECT m.name, s.share_paisa FROM expense_shares s JOIN members m ON m.id = s.member_id WHERE s.expense_id = :e ORDER BY m.id');
            $sh->execute([':e' => $id]);
            $shares = [];
            foreach ($sh as $r) {
                $shares[$r['name']] = (int) $r['share_paisa'];
            }
            $new = $pdo->prepare('INSERT INTO expenses (trip_id, description, amount_paisa, currency, original_paisa, payer_id, expense_date,
                                  category, split_mode, kind, note, edited, created_at)
                                  SELECT trip_id, description, amount_paisa, currency, original_paisa, payer_id, :today, category, split_mode, kind, note, 0, :now
                                  FROM expenses WHERE id = :id AND trip_id = :t');
            $new->execute([':today' => date('Y-m-d'), ':now' => time(), ':id' => $id, ':t' => $trip]);
            $newId = (int) $pdo->lastInsertId();
            self::storeShares($newId, $shares, $roster);
            self::log($trip, sprintf('Repeated “%s” (%s) dated today.', $old['description'], self::rs((int) $old['amount_paisa'])));
            $pdo->commit();
            return $newId;
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    public static function settle(int $trip, array $in): int
    {
        $roster = self::roster($trip);
        $from = self::memberKey($roster, $in['from'] ?? null, 'from');
        $to = self::memberKey($roster, $in['to'] ?? null, 'to');
        if ($from === $to) {
            throw new ApiException(422, 'A member cannot pay themselves.', 'validation', 'to');
        }
        $amount = $in['amount'] ?? null;
        if (!is_int($amount) || $amount < 1 || $amount > self::MAX_RUPEES * 100) {
            throw new ApiException(422, 'Settlement amount must be a positive whole number of paisa.', 'validation', 'amount');
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $id = self::insertExpense($trip, [
                'desc' => "$from paid $to to settle debt", 'cents' => $amount, 'orig' => $amount, 'cur' => 'PKR',
                'payer' => $from, 'date' => date('Y-m-d'), 'cat' => 'Settlement', 'mode' => 'exact',
                'shares' => [$to => $amount], 'kind' => 'settlement', 'note' => 'Marked as settled via Debt Simplification engine',
            ], $roster);
            self::log($trip, sprintf('Settlement recorded: %s paid %s %s.', $from, $to, self::rs($amount)));
            $pdo->commit();
            return $id;
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    private static function memberKey(array $roster, mixed $name, string $field): string
    {
        foreach ($roster as $n => $_) {
            if (is_string($name) && mb_strtolower($n) === mb_strtolower($name)) {
                return $n;
            }
        }
        throw new ApiException(422, 'Unknown member.', 'validation', $field);
    }

    public static function addMember(int $trip, mixed $rawName): string
    {
        $name = self::validMemberName($rawName);
        $roster = self::roster($trip);
        if (count($roster) >= self::MAX_MEMBERS) {
            throw new ApiException(409, 'A group can have at most ' . self::MAX_MEMBERS . ' members.', 'conflict', 'name');
        }
        foreach ($roster as $n => $_) {
            if (mb_strtolower($n) === mb_strtolower($name)) {
                throw new ApiException(409, "A member named \"$name\" is already in the group.", 'conflict', 'name');
            }
        }
        db()->prepare('INSERT INTO members (trip_id, name) VALUES (:t, :n)')->execute([':t' => $trip, ':n' => $name]);
        self::log($trip, "$name joined the expedition group.");
        return $name;
    }

    public static function removeMember(int $trip, mixed $rawName): void
    {
        $roster = self::roster($trip);
        $name = self::memberKey($roster, $rawName, 'name');
        if (count($roster) <= 2) {
            throw new ApiException(409, 'A group must have at least 2 members.', 'conflict');
        }
        $id = $roster[$name];
        $pdo = db();
        $st = $pdo->prepare('SELECT COUNT(*) FROM expenses e WHERE e.trip_id = :t AND e.deleted_at IS NULL AND
                             (e.payer_id = :m OR EXISTS (SELECT 1 FROM expense_shares s WHERE s.expense_id = e.id AND s.member_id = :m2))');
        $st->execute([':t' => $trip, ':m' => $id, ':m2' => $id]);
        if ((int) $st->fetchColumn() > 0) {
            throw new ApiException(409, "$name is part of existing expenses and cannot be removed.", 'conflict');
        }
        $pdo->beginTransaction();
        try {
            // Only soft-deleted rows can still point at this member; purge them so the foreign keys allow the delete.
            $pdo->prepare('DELETE FROM expenses WHERE trip_id = :t AND deleted_at IS NOT NULL AND
                           (payer_id = :m OR id IN (SELECT expense_id FROM expense_shares WHERE member_id = :m2))')
                ->execute([':t' => $trip, ':m' => $id, ':m2' => $id]);
            $pdo->prepare('DELETE FROM members WHERE id = :m AND trip_id = :t')->execute([':m' => $id, ':t' => $trip]);
            self::log($trip, "$name was removed from the group.");
            $pdo->commit();
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    public static function setBudget(int $trip, mixed $raw): int
    {
        $paisa = ($raw === '' || $raw === null || $raw === 0 || $raw === '0') ? 0 : self::toPaisa($raw, 'budget', true);
        db()->prepare('UPDATE trips SET budget_paisa = :b WHERE id = :t')->execute([':b' => $paisa, ':t' => $trip]);
        return $paisa;
    }

    public static function clearLog(int $trip): void
    {
        db()->prepare('DELETE FROM activity_log WHERE trip_id = :t')->execute([':t' => $trip]);
    }

    /* --------------------------- Import / Reset / Seed ---------------------- */

    public static function wipe(int $trip): void
    {
        $pdo = db();
        $pdo->prepare('DELETE FROM expenses WHERE trip_id = :t')->execute([':t' => $trip]);   // shares cascade
        $pdo->prepare('DELETE FROM members WHERE trip_id = :t')->execute([':t' => $trip]);
        $pdo->prepare('DELETE FROM activity_log WHERE trip_id = :t')->execute([':t' => $trip]);
    }

    public static function importState(int $trip, array $data): int
    {
        $names = [];
        foreach (is_array($data['members'] ?? null) ? array_slice($data['members'], 0, self::MAX_MEMBERS) : [] as $m) {
            $names[] = self::validMemberName($m);
        }
        $names = array_values(array_unique($names));
        if (count($names) < 2) {
            throw new ApiException(422, 'Import needs at least 2 valid members.', 'validation');
        }
        $records = [];
        foreach (array_slice(is_array($data['expenses'] ?? null) ? $data['expenses'] : [], 0, 500) as $x) {
            if (!is_array($x)) {
                continue;
            }
            $kind = ($x['kind'] ?? '') === 'settlement' ? 'settlement' : 'expense';
            $cur = isset(self::RATES[$x['cur'] ?? '']) ? $x['cur'] : 'PKR';
            $cat = in_array($x['cat'] ?? '', self::CATEGORIES, true) ? $x['cat'] : 'Food';
            $mode = in_array($x['mode'] ?? '', self::MODES, true) ? $x['mode'] : 'equal';
            $cents = $x['cents'] ?? null;
            if (!is_int($cents) || $cents < 1 || $cents > 100_000_000_000 || !in_array($x['payer'] ?? null, $names, true)
                || !is_array($x['shares'] ?? null) || !$x['shares']) {
                continue;
            }
            $shares = [];
            foreach ($x['shares'] as $n => $p) {
                if (in_array($n, $names, true) && is_int($p) && $p >= 0) {
                    $shares[$n] = $p;
                }
            }
            if (!$shares || array_sum($shares) !== $cents) {
                continue;        // same consistency rule as Assignment 1: shares must add up to the total
            }
            try {
                $date = self::validDate($x['date'] ?? null);
                $desc = self::cleanText($x['desc'] ?? null, 'Description', 3, 60);
                $note = self::cleanText($x['note'] ?? '', 'Note', 0, 120, false);
            } catch (ApiException) {
                continue;
            }
            $records[] = ['desc' => $desc, 'note' => $note, 'cur' => $cur, 'cents' => $cents,
                'orig' => (is_int($x['orig'] ?? null) && $x['orig'] > 0) ? $x['orig'] : $cents, 'cat' => $cat, 'payer' => $x['payer'],
                'date' => $date, 'mode' => $mode, 'shares' => $shares, 'kind' => $kind, 'edited' => !empty($x['edited'])];
        }
        $pdo = db();
        $pdo->beginTransaction();
        try {
            self::wipe($trip);
            $ins = $pdo->prepare('INSERT INTO members (trip_id, name) VALUES (:t, :n)');
            foreach ($names as $n) {
                $ins->execute([':t' => $trip, ':n' => $n]);
            }
            $roster = self::roster($trip);
            foreach ($records as $r) {
                self::insertExpense($trip, $r, $roster);
            }
            $budget = (is_int($data['budget'] ?? null) && $data['budget'] >= 0 && $data['budget'] <= 100_000_000_000) ? $data['budget'] : 0;
            $pdo->prepare('UPDATE trips SET budget_paisa = :b WHERE id = :t')->execute([':b' => $budget, ':t' => $trip]);
            self::log($trip, sprintf('Restored state with %d transactions from imported JSON file.', count($records)));
            $pdo->commit();
            return count($records);
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    /** The 8 Hunza & Skardu sample records from Assignment 1. */
    public static function seedSample(int $trip): void
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            self::wipe($trip);
            $names = ['Zun (Leader)', 'Ali', 'Hira', 'Bilal'];
            $ins = $pdo->prepare('INSERT INTO members (trip_id, name) VALUES (:t, :n)');
            foreach ($names as $n) {
                $ins->execute([':t' => $trip, ':n' => $n]);
            }
            $roster = self::roster($trip);
            $pdo->prepare('UPDATE trips SET budget_paisa = 8500000 WHERE id = :t')->execute([':t' => $trip]);
            $mk = fn(string $desc, int $rs, string $payer, string $date, string $cat, array $who, array $extra = []) => array_merge([
                'desc' => $desc, 'cents' => $rs * 100, 'orig' => $rs * 100, 'cur' => 'PKR', 'payer' => $payer, 'date' => $date,
                'cat' => $cat, 'mode' => 'equal', 'shares' => self::equalSplit($rs * 100, $who), 'kind' => 'expense', 'note' => '', 'edited' => 0,
            ], $extra);
            $rows = [
                $mk('Karimabad Hunza Hotel (2 Nights)', 24000, 'Ali', '2026-10-24', 'Stay', $names, ['note' => 'Advance deposit paid via JazzCash']),
                $mk('Islamabad to Gilgit High-Octane Fuel', 12500, 'Zun (Leader)', '2026-10-24', 'Travel', $names, ['note' => 'Filled tank at PSO Babusar']),
                $mk('Trout Fish Dinner at Attabad Lake', 7800, 'Hira', '2026-10-25', 'Food', $names),
                $mk('Baltit Fort Guided Tour Tickets', 3200, 'Bilal', '2026-10-25', 'Leisure', ['Zun (Leader)', 'Hira', 'Bilal'], ['note' => 'Ali rested at hotel due to fatigue']),
                $mk('Local SCOM 4G Connectivity SIMs', 2400, 'Hira', '2026-10-26', 'Utilities', $names),
                $mk('Deosai Plains 4x4 Jeep Safari Rental', 15000, 'Zun (Leader)', '2026-10-26', 'Travel', $names, ['cur' => 'USD', 'orig' => 5357, 'note' => 'Foreign tourist driver rate paid in USD']),
                $mk('Dry Fruit & Walnut Cake Souvenirs', 4800, 'Ali', '2026-10-27', 'Shopping', $names, [
                    'mode' => 'percent', 'edited' => 1, 'note' => 'Zun purchased extra apricot oil',
                    'shares' => ['Zun (Leader)' => 192000, 'Ali' => 96000, 'Hira' => 96000, 'Bilal' => 96000]]),
                ['desc' => 'Bilal reimbursed Ali via Raast transfer', 'cents' => 400000, 'orig' => 400000, 'cur' => 'PKR', 'payer' => 'Bilal',
                    'date' => '2026-10-27', 'cat' => 'Settlement', 'mode' => 'exact', 'shares' => ['Ali' => 400000], 'kind' => 'settlement',
                    'note' => 'Raast instant transaction ID #982314', 'edited' => 0],
            ];
            foreach ($rows as $r) {
                self::insertExpense($trip, $r, $roster);
            }
            self::log($trip, 'Zun created the Hunza & Skardu Expedition group with 4 members.');
            self::log($trip, 'Sample dataset of 8 records loaded.');
            $pdo->commit();
        } catch (Throwable $t) {
            $pdo->rollBack();
            throw $t;
        }
    }

    /* ------------------------------ Accounts -------------------------------- */

    public static function createAccount(string $username, string $password): int
    {
        $pdo = db();
        $pdo->beginTransaction();
        try {
            $pdo->prepare('INSERT INTO users (username, password_hash, created_at) VALUES (:u, :p, :c)')
                ->execute([':u' => $username, ':p' => password_hash($password, PASSWORD_DEFAULT), ':c' => time()]);
            $uid = (int) $pdo->lastInsertId();
            $pdo->prepare('INSERT INTO trips (user_id, title, budget_paisa) VALUES (:u, :t, 0)')
                ->execute([':u' => $uid, ':t' => 'Hunza & Skardu Expedition, Autumn 2026']);
            $trip = (int) $pdo->lastInsertId();
            $pdo->commit();
            self::seedSample($trip);
            return $uid;
        } catch (Throwable $t) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $t;
        }
    }
}
