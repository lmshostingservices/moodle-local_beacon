<?php
// This file is part of Moodle - https://moodle.org/
//
// Moodle is free software: you can redistribute it and/or modify
// it under the terms of the GNU General Public License as published by
// the Free Software Foundation, either version 3 of the License, or
// (at your option) any later version.
//
// Moodle is distributed in the hope that it will be useful,
// but WITHOUT ANY WARRANTY; without even the implied warranty of
// MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
// GNU General Public License for more details.
//
// You should have received a copy of the GNU General Public License
// along with Moodle.  If not, see <https://www.gnu.org/licenses/>.

/**
 * A ready-made report: a named, self-contained table.
 *
 * @package    local_beacon
 * @copyright  2026 LMS Hosting Services
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */

namespace local_beacon\local;

/**
 * A report owns one hand-written query and the columns it returns.
 */
class report {
    /** @var string Machine id. */
    public string $id;
    /** @var string Family key. */
    public string $family;
    /** @var string Icon key. */
    public string $icon;
    /** @var string Grain description string key suffix. */
    public string $grain;
    /** @var bool Default on. */
    public bool $defaulton;
    /** @var array Column definitions: list of [key, label, type]. */
    public array $columns;
    /** @var callable Returns [rows[], total] given (moodle_database, filterset, limit). */
    private $runfn;
    /** @var string|null Required table. */
    public ?string $requirestable;
    /** @var string[] Further tables that must all exist (e.g. two optional plugins). */
    public array $requirestables = [];
    /** @var string[] Filter types this report offers, in display order. */
    public array $filters;
    /** @var string|null Column-label string key the date range applies to. */
    public ?string $datelabel;

    /** @var string Plugin whose language file holds this report's strings. */
    public string $component = 'local_beacon';

    /**
     * Constructor.
     *
     * @param array $d Definition.
     */
    public function __construct(array $d) {
        $this->component = $d['component'] ?? 'local_beacon';
        $this->id            = $d['id'];
        $this->family        = $d['family'];
        $this->icon          = $d['icon'] ?? 'doc';
        $this->grain         = $d['grain'];
        $this->defaulton     = $d['defaulton'] ?? true;
        $this->columns       = $d['columns'];
        $this->runfn         = $d['run'];
        $this->requirestable = $d['requirestable'] ?? null;
        $this->requirestables = $d['requirestables'] ?? [];
        $this->filters       = $d['filters'] ?? [];
        $this->datelabel     = $d['datelabel'] ?? null;
        $this->personal      = $d['personal'] ?? false;
        $this->schedulable   = $d['schedulable'] ?? true;
        $this->scopedfilters = $d['scopedfilters'] ?? false;
        $this->requestscoped = $d['requestscoped'] ?? false;
    }

    /**
     * @var bool True when the report reads selectors from the request outside the
     * filter set (e.g. a per-learner drill-down keyed by userid/courseid) and is
     * scoped to the viewer. Such a report is never served from the shared result
     * cache, since its key would not vary by those selectors or the viewer.
     */
    public bool $requestscoped = false;

    /** @var bool True for learner self-view reports (bound to the current user). */
    public bool $personal = false;

    /** @var bool Whether scheduled email delivery is allowed for this report. */
    public bool $schedulable = true;

    /**
     * @var bool When true, the entity filter option lists (course, category,
     * group, trainer) are limited to what the viewer is entitled to see, to
     * match a report whose rows are already viewer-scoped.
     */
    public bool $scopedfilters = false;

    /**
     * Whether this report offers any server-side filters.
     *
     * @return bool
     */
    public function has_filters(): bool {
        return !empty($this->filters);
    }

    /**
     * Whether this report can be safely shown to a non-admin teacher — i.e. it has
     * a course / category / group / trainer dimension the viewer scope can pin to
     * their own courses. Reports without one (site-wide people directories, role
     * and policy lists) are admin-only, since they cannot be limited to a teacher's
     * learners.
     *
     * @return bool
     */
    public function scopeable_for_teacher(): bool {
        return !empty(array_intersect(['course', 'category', 'group', 'trainer'], $this->filters));
    }

    /**
     * Is the required table present on this site?
     *
     * @return bool
     */
    public function is_available(): bool {
        global $DB;
        $dbman = $DB->get_manager();
        foreach (array_merge($this->requirestable === null ? [] : [$this->requirestable], $this->requirestables) as $t) {
            if (!$dbman->table_exists($t)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Report name.
     *
     * @return string
     */
    public function name(): string {
        return get_string('r_' . $this->id, $this->component);
    }

    /**
     * One-line description, shown on the card and detail page.
     *
     * @return string
     */
    public function description(): string {
        return get_string('r_' . $this->id . '_desc', $this->component);
    }

    /**
     * The grain label, e.g. "One row per learner".
     *
     * @return string
     */
    public function grainlabel(): string {
        $sm = get_string_manager();
        $component = $sm->string_exists('grain_' . $this->grain, 'local_beacon') ? 'local_beacon' : $this->component;
        return get_string('grain_' . $this->grain, $component);
    }

    /**
     * A column's label.
     *
     * @param array $c column definition [key, labelkey, type]
     * @return string
     */
    public function columnlabel(array $c): string {
        return get_string($c[1], $this->component);
    }

    /**
     * A column's hover help, or ''.
     *
     * @param array $c column definition
     * @return string
     */
    public function columnhelp(array $c): string {
        $sm = get_string_manager();
        return $sm->string_exists($c[1] . '_help', $this->component) ? get_string($c[1] . '_help', $this->component) : '';
    }

    /**
     * Run the report.
     *
     * @param filterset $filters The active filters (also carries the context).
     * @param int $limit Row cap for preview/paging (0 = a safe default).
     * @return array{rows: array, total: int, error: bool}
     */
    public function run(filterset $filters, int $limit = 100): array {
        global $DB, $USER;

        // Short-lived result cache: a repeat open / page / export of the same
        // filtered view is served without re-running the query. Personal
        // (learner self-view) reports are keyed by user, so one learner's rows
        // can never be served to another from this shared application cache.
        // Request-scoped reports (a per-learner drill-down keyed by request
        // params and the viewer) must NOT use the shared result cache: their key
        // would not vary by those selectors, so one learner's rows could be
        // served to another viewer within the cache window. Always run fresh.
        $cache = $this->requestscoped ? null : \cache::make('local_beacon', 'reports');
        $key = $this->id . '_' . $filters->context->id . '_' . $limit . '_' . $filters->signature()
            . ($this->personal ? '_u' . (int) $USER->id : '');
        if ($cache !== null) {
            $cached = $cache->get($key);
            if ($cached !== false) {
                return $cached;
            }
        }

        try {
            [$rows, $total] = ($this->runfn)($DB, $filters, $limit);
        } catch (\Throwable $e) {
            debugging('Beacon report ' . $this->id . ' failed: ' . $e->getMessage(), DEBUG_DEVELOPER);
            return ['rows' => [], 'total' => 0, 'error' => true];
        }

        $result = ['rows' => $rows, 'total' => $total, 'error' => false];
        if ($cache !== null) {
            $cache->set($key, $result);
        }
        return $result;
    }
}
