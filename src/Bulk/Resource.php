<?php

declare(strict_types=1);

namespace App\Bulk;

use App\Database;

/**
 * One kind of record that supports bulk actions (articles, comments, tags …). Each resource reuses the CMS's existing
 * services for the actual change (Workflow, Comments::moderate, Tags::delete …); this class only describes:
 *
 *  - which actions exist, with their label, icon, the record states they apply to and the input they need;
 *  - who may use the section (allowed()) and each record (authorize(), checked again for every record);
 *  - how a list filter selects records (filterSql(), the same filters as the admin list, validated here);
 *  - how one record is changed (apply()) and exported (exportRow()).
 *
 * Records carry "state tokens" (e.g. "published featured comments-open"): an action lists the tokens it applies to
 * and the toolbar offers only actions that apply to at least one selected record. Every record is checked again on
 * the server; a record the action does not apply to is reported as skipped with the reason, never silently ignored.
 */
abstract class Resource
{
    /** @var array<string,true> per-request cache of permission checks */
    protected array $memo = [];

    abstract public function key(): string;

    /** [singular, plural] */
    abstract public function nouns(): array;

    /** May the signed-in user use bulk actions on this section at all? */
    abstract public function allowed(): bool;

    /**
     * action => [
     *   'label' => string, 'icon' => Font Awesome name, 'group' => toolbar group,
     *   'when'  => list of state tokens the action applies to ([] = every record),
     *   'danger'=> bool (red, confirmation), 'confirm' => text shown before running (null = none),
     *   'typed' => bool (the user has to type DELETE: permanent deletion),
     *   'params'=> [name => ['type' => select|datetime|number|text, 'label' => …, 'options' => [value => label], 'required' => bool]],
     * ]
     * Only actions the signed-in user may run are returned.
     */
    abstract public function actions(): array;

    /** Main table, for selecting by filter. */
    abstract protected function table(): string;

    /** Table alias used by filterSql(). */
    protected function alias(): string
    {
        return 't';
    }

    /** FROM clause for selecting by filter (joins allowed; the main table must use alias()). */
    protected function from(): string
    {
        return $this->table() . ' ' . $this->alias();
    }

    /**
     * WHERE clause (without "WHERE", alias t) and parameters for the list filters. Unknown filters are ignored, values
     * are validated; the clause always includes the visibility rules (e.g. contributors see their own stories only).
     * @return array{0:string,1:array<string,mixed>}
     */
    abstract public function filterSql(array $filters): array;

    /** @param list<int> $ids @return array<int,array<string,mixed>> rows by id (only records the user may see) */
    abstract public function load(array $ids): array;

    /** @return list<string> state tokens of a record */
    abstract public function states(array $row): array;

    /** Short label of a record for reports ("“Title”", "#tag"). */
    abstract public function title(array $row): string;

    /**
     * Change one record. Throws Skip when the action does not apply (with the reason) and \RuntimeException (or any
     * error) when it fails. Returns a short note for the report ('' = done).
     */
    abstract public function apply(array $row, string $action, array $params, int $seq): string;

    /** Validate and normalise the input of an action; throws \InvalidArgumentException with a message for the user. */
    public function params(string $action, array $raw): array
    {
        $def = $this->actions()[$action]['params'] ?? [];
        $out = [];
        foreach ($def as $name => $p) {
            $v = $raw[$name] ?? '';
            $v = is_string($v) ? trim($v) : (is_scalar($v) ? (string) $v : '');
            if ($v === '' && !empty($p['required'])) {
                throw new \InvalidArgumentException(($p['label'] ?? $name) . ' is required.');
            }
            switch ($p['type']) {
                case 'select':
                    if ($v !== '' && !array_key_exists($v, $p['options'] ?? [])) {
                        throw new \InvalidArgumentException('Choose a valid ' . strtolower((string) ($p['label'] ?? $name)) . '.');
                    }
                    break;
                case 'number':
                    if ($v !== '' && (!preg_match('/^\d{1,6}$/', $v) || (int) $v < (int) ($p['min'] ?? 0) || (int) $v > (int) ($p['max'] ?? 999999))) {
                        throw new \InvalidArgumentException(($p['label'] ?? $name) . ' must be a number between ' . (int) ($p['min'] ?? 0) . ' and ' . (int) ($p['max'] ?? 999999) . '.');
                    }
                    break;
                case 'datetime':
                    if ($v !== '' && \App\Workflow::parseLocal($v) === null) {
                        throw new \InvalidArgumentException(($p['label'] ?? $name) . ' is not a valid date and time.');
                    }
                    break;
                default:
                    $v = mb_substr($v, 0, (int) ($p['max'] ?? 500));
            }
            $out[$name] = $v;
        }
        return $out;
    }

    /** Checked once per job before any record is touched (e.g. "the schedule time must be in the future"). */
    public function prepare(string $action, array $params): void
    {
    }

    /** Whether apply() should run inside a database transaction (false when the service it calls has its own). */
    public function transactional(string $action): bool
    {
        return true;
    }

    /** Called once when a job has processed every record (cache clearing and the like). */
    public function finish(string $action, int $ok, int $jobId): void
    {
    }

    /** @return list<string> CSV header */
    public function exportColumns(): array
    {
        return ['id'];
    }

    /** @return list<scalar|null> */
    public function exportRow(array $row): array
    {
        return [(int) $row['id']];
    }

    // ------------------------------------------------------------------ shared helpers

    /** Ids matching the filters, in id order, in pages (keyset pagination: no huge OFFSETs or IN lists). */
    public function matchingIds(array $filters, int $afterId, int $limit): array
    {
        [$where, $params] = $this->filterSql($filters);
        $params[':bulk_after'] = $afterId;
        return array_map('intval', array_column(Database::select(
            'SELECT ' . $this->alias() . '.id FROM ' . $this->from() . ' WHERE (' . $where . ') AND ' . $this->alias() . '.id > :bulk_after ORDER BY ' . $this->alias() . '.id LIMIT ' . max(1, min(5000, $limit)),
            $params
        ), 'id'));
    }

    public function countMatching(array $filters): int
    {
        [$where, $params] = $this->filterSql($filters);
        return (int) Database::scalar('SELECT COUNT(*) FROM ' . $this->from() . ' WHERE ' . $where, $params);
    }

    /**
     * How many matching records carry each state token (the toolbar uses it to offer the right actions for an
     * "all matching" selection). Resources with cheap SQL for their tokens override this.
     * @return array<string,int>
     */
    public function stateCounts(array $filters, int $sample = 2000): array
    {
        $ids = $this->matchingIds($filters, 0, $sample);
        $out = [];
        foreach (array_chunk($ids, 200) as $chunk) {
            foreach ($this->load($chunk) as $row) {
                foreach ($this->states($row) as $t) { $out[$t] = ($out[$t] ?? 0) + 1; }
            }
        }
        return $out;
    }

    /** "IN (…)" for a list of integers (already validated, at most a few hundred per call). */
    protected static function inList(array $ids): string
    {
        $ids = array_values(array_filter(array_map('intval', $ids), static fn (int $i): bool => $i > 0));
        return $ids === [] ? '(0)' : '(' . implode(',', $ids) . ')';
    }

    /** Rows of $sql (which must contain "{in}") for $ids, keyed by id. */
    protected static function byId(string $sql, array $ids, array $params = []): array
    {
        $out = [];
        foreach (Database::select(str_replace('{in}', self::inList($ids), $sql), $params) as $r) {
            $out[(int) $r['id']] = $r;
        }
        return $out;
    }

    /** Whether a record has any of the tokens an action applies to. */
    public function applies(string $action, array $row): bool
    {
        $when = $this->actions()[$action]['when'] ?? [];
        return $when === [] || array_intersect($when, $this->states($row)) !== [];
    }
}
