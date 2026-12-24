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

namespace local_enrolconditions;

use local_enrolconditions\condition\editor_access;
use local_enrolconditions\condition\manager;
use stdClass;

/**
 * Tree of conditions combined with AND, OR and NOT, stored as JSON.
 *
 * Format: the root is always a group.
 * - Group: {"op": "and"|"or", "negate": bool, "children": [node, ...]}
 * - Condition: {"type": "<condition type>", "negate": bool, "config": {...}}
 *
 * An empty root group (or no tree at all) has no conditions and is always met. A nested group without conditions
 * is evaluated as if it were not there, negated or not: "any of [a cohort, an empty group]" asks for the cohort.
 * validate() refuses a new one; a stored one keeps working that way.
 *
 * The evaluation uses three values: true, false and null (unknown). A condition whose type is no
 * longer installed or is disabled is unknown, and so is one whose check throws. AND is false if any
 * child is false, otherwise unknown if any child is unknown; OR is true if any child is true,
 * otherwise unknown if any child is unknown; NOT keeps unknown as unknown. Callers decide what
 * unknown means: enrol_conditional refuses new enrolments and takes no action on existing ones.
 *
 * @package    local_enrolconditions
 * @copyright  2026 Kelson Medeiros <kelsoncm@gmail.com>
 * @license    https://www.gnu.org/copyleft/gpl.html GNU GPL v3 or later
 */
class tree {
    /** @var string Operator of a group whose children must all be met. */
    public const OP_AND = 'and';

    /** @var string Operator of a group with at least one child met. */
    public const OP_OR = 'or';

    /** @var int Maximum depth of nested groups, the root included. */
    public const MAX_DEPTH = 5;

    /** @var int Maximum number of nodes (groups and conditions) in a tree. */
    public const MAX_NODES = 100;

    /** @var int Levels of arrays inside a configuration, far above what any condition stores and below json_encode()'s own. */
    public const MAX_CONFIG_DEPTH = 64;

    /** @var int Flags of json_encode(): no characters that HTML or PARAM_NOTAGS would touch. */
    public const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE;

    /** @var array|null Root group without the groups that hold no condition ({@see evaluated_root()}); null until needed. */
    private ?array $evaluatedroot = null;

    /**
     * Constructor.
     *
     * @param array $root Root group, already normalised.
     */
    protected function __construct(
        /** @var array Root group. */
        protected array $root,
    ) {
    }

    /**
     * Tree without conditions.
     *
     * @return self
     */
    public static function empty(): self {
        return new self(['op' => self::OP_AND, 'negate' => false, 'children' => []]);
    }

    /**
     * Builds a tree from its JSON, checking only the structure (not the condition types or configs).
     *
     * @param string|null $json Stored JSON; null or an empty string give an empty tree.
     * @return self
     * @throws invalid_tree_exception When the JSON or its structure is invalid.
     */
    public static function from_json(?string $json): self {
        if ($json === null || trim($json) === '') {
            return self::empty();
        }
        $data = json_decode($json, true);
        if (!is_array($data)) {
            throw new invalid_tree_exception(get_string('treeinvalidjson', 'local_enrolconditions'));
        }
        return self::from_array($data);
    }

    /**
     * Builds a tree from its decoded array, checking only the structure.
     *
     * @param array $data
     * @return self
     * @throws invalid_tree_exception When the structure is invalid.
     */
    public static function from_array(array $data): self {
        $errors = [];
        $count = 0;
        $root = self::normalise_node($data, '', 1, $count, $errors);
        if ($root !== null && !isset($root['op'])) {
            $errors[] = get_string('treerootnotgroup', 'local_enrolconditions');
        }
        if ($errors) {
            throw new invalid_tree_exception(implode("\n", $errors));
        }
        return new self($root);
    }

    /**
     * JSON to store; null when the tree has no conditions.
     *
     * A tree json_encode() cannot write throws: null and an empty string both mean "no conditions", which opens
     * the course to everybody. {@see normalise_node()} refuses such a configuration before.
     *
     * @return string|null
     * @throws \JsonException
     */
    public function to_json(): ?string {
        if ($this->is_empty()) {
            return null;
        }
        return json_encode($this->root, self::JSON_FLAGS | JSON_THROW_ON_ERROR);
    }

    /**
     * Root group as an array.
     *
     * @return array
     */
    public function to_array(): array {
        return $this->root;
    }

    /**
     * Whether the tree has no conditions, so that everybody meets it.
     *
     * Groups without conditions do not count. A tree made only of them is empty too, unless one is negated, the root
     * included: "must not [nothing]" asks for something nobody can read, so that tree is not empty and evaluates to
     * unknown. A root with nothing in it at all is always empty.
     *
     * @return bool
     */
    public function is_empty(): bool {
        if (!$this->root['children']) {
            return true;
        }
        return !$this->evaluated_root()['children'] && !$this->root['negate'] && !self::has_negated_group($this->root);
    }

    /**
     * Root group as it is evaluated, without the nested groups that hold no condition at any depth.
     *
     * @return array
     */
    private function evaluated_root(): array {
        return $this->evaluatedroot ??= self::without_empty_groups($this->root);
    }

    /**
     * Copy of a group without the nested groups that hold no condition at any depth.
     *
     * @param array $group
     * @return array
     */
    private static function without_empty_groups(array $group): array {
        $children = [];
        foreach ($group['children'] as $child) {
            if (!isset($child['type'])) {
                $child = self::without_empty_groups($child);
                if (!$child['children']) {
                    continue;
                }
            }
            $children[] = $child;
        }
        return ['children' => $children] + $group;
    }

    /**
     * Whether a group holds a negated group, at any depth; its own negation does not count.
     *
     * @param array $group
     * @return bool
     */
    private static function has_negated_group(array $group): bool {
        foreach ($group['children'] as $child) {
            if (!isset($child['type']) && ($child['negate'] || self::has_negated_group($child))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Condition types used in the tree.
     *
     * @return string[]
     */
    public function get_types(): array {
        $types = [];
        self::walk($this->root, function (array $node) use (&$types): void {
            if (isset($node['type'])) {
                $types[$node['type']] = true;
            }
        });
        return array_keys($types);
    }

    /**
     * Fully qualified names of the events that may change the result of the tree.
     *
     * @return string[]
     */
    public function get_observed_events(): array {
        $events = [];
        foreach ($this->get_types() as $type) {
            $condition = manager::get_condition($type);
            if ($condition) {
                foreach ($condition->get_observed_events() as $event) {
                    $events[ltrim($event, '\\')] = true;
                }
            }
        }
        return array_keys($events);
    }

    /**
     * Validates the condition types and configurations.
     *
     * New conditions must be of an enabled type. Types in $allowedtypes (usually the types of the
     * tree saved before) are accepted even when disabled or not installed, so an existing tree can
     * still be saved; their configuration is only validated when the type is installed.
     *
     * With a context, every condition that is not stored unchanged in $previous (same type and
     * configuration, wherever it sits in the tree, see {@see editor_access::check_node()}, the one definition of
     * that rule) is first asked base::check_access(): whether the user saving the tree may reference what its
     * configuration names; only when it may is its configuration validated, so a missing record and one out of
     * reach get the same answer ({@see editor_access::validate_node()}). A condition already stored is not asked
     * again, so a teacher can edit a tree in which somebody else wrote a condition the teacher could not have
     * written, and learns precisely when a record it names is gone.
     *
     * A nested group without conditions is refused, except in a tree equal to $previous: one stored before this rule
     * is ignored by the evaluation and does not block a change to the other fields of its instance.
     *
     * @param string[] $allowedtypes Types accepted even when not enabled.
     * @param \context|null $context Course context of the enrolment instance; null skips the access check.
     * @param tree|null $previous Tree stored before this one; null when there is none.
     * @return string[] Error messages; empty when valid.
     */
    public function validate(array $allowedtypes = [], ?\context $context = null, ?tree $previous = null): array {
        $errors = [];
        $stored = $previous ? editor_access::get_node_keys($previous->to_array()) : [];
        $emptygroup = false;
        self::walk($this->root, function (array $node, string $path) use (&$emptygroup): void {
            $emptygroup = $emptygroup || ($path !== '' && !isset($node['type']) && !$node['children']);
        });
        self::walk($this->root, function (array $node) use (&$errors, $allowedtypes, $context, $stored): void {
            if (!isset($node['type'])) {
                return;
            }
            $type = $node['type'];
            $condition = manager::get_condition($type);
            $allowed = in_array($type, $allowedtypes, true);
            if (!$allowed && (!$condition || !manager::is_enabled($type))) {
                $errors[] = get_string('treeunknowntype', 'local_enrolconditions', $type);
                return;
            }
            if (!$condition) {
                return;
            }
            $messages = editor_access::validate_node($condition, $type, $node['config'], $context, $stored);
            foreach ($messages as $message) {
                $errors[] = get_string(
                    'treeconditionerror',
                    'local_enrolconditions',
                    ['name' => $condition->get_name(), 'error' => $message]
                );
            }
        });
        if ($emptygroup && $previous?->to_array() != $this->root) {
            $errors[] = get_string('treeemptygroup', 'local_enrolconditions');
        }
        return $errors;
    }

    /**
     * Evaluates the tree for a user.
     *
     * Without explanations the evaluation stops at the first child that decides a group (false in
     * AND, true in OR) and the result has no failures; the value is the same three-valued result.
     * Callers that show the failures to a user ask for the explanations.
     *
     * @param int $userid
     * @param stdClass $instance Enrolment instance passed to the conditions.
     * @param bool $explain Whether to build the explanation of what is not met.
     * @return tree_result
     */
    public function evaluate(int $userid, stdClass $instance, bool $explain = true): tree_result {
        $root = $this->evaluated_root();
        if (!$root['children'] && !$this->is_empty()) {
            $unknown = ['message' => get_string('failureunknown', 'local_enrolconditions'), 'children' => []];
            return new tree_result(null, $explain ? [$unknown] : []);
        }
        $enabled = array_fill_keys(manager::get_enabled_types(), true);
        if (!$explain) {
            return new tree_result($this->value_of_node($root, $userid, $instance, $enabled), []);
        }
        $failures = [];
        $met = $this->evaluate_node($root, $userid, $instance, $failures, $enabled);
        return new tree_result($met, $failures);
    }

    /**
     * Value of a node, without explanations, stopping at the first child that decides its group.
     *
     * @param array $node
     * @param int $userid
     * @param stdClass $instance
     * @param array $enabled Enabled condition types, as keys.
     * @return bool|null True, false or null (unknown).
     */
    protected function value_of_node(array $node, int $userid, stdClass $instance, array $enabled): ?bool {
        if (isset($node['type'])) {
            return $this->condition_value($node, $userid, $instance, $enabled);
        }
        $value = true;
        if ($node['children']) {
            // The value that decides the group: false in AND, true in OR. Unknown children only matter
            // when no child decides.
            $decisive = $node['op'] === self::OP_OR;
            $value = !$decisive;
            foreach ($node['children'] as $child) {
                $childvalue = $this->value_of_node($child, $userid, $instance, $enabled);
                if ($childvalue === $decisive) {
                    $value = $decisive;
                    break;
                }
                if ($childvalue === null) {
                    $value = null;
                }
            }
        }
        if ($node['negate'] && $value !== null) {
            $value = !$value;
        }
        return $value;
    }

    /**
     * Evaluates one node.
     *
     * @param array $node
     * @param int $userid
     * @param stdClass $instance
     * @param array $failures Receives the explanation of the node when it is not met.
     * @param array $enabled Enabled condition types, as keys.
     * @return bool|null True, false or null (unknown).
     */
    protected function evaluate_node(array $node, int $userid, stdClass $instance, array &$failures, array $enabled): ?bool {
        if (isset($node['type'])) {
            return $this->evaluate_condition($node, $userid, $instance, $failures, $enabled);
        }

        // Every item of a list is needed, except where one of several alternatives is enough: there, each alternative
        // is one item, whatever it lacks.
        $alternatives = $node['op'] === self::OP_OR && count($node['children']) > 1;
        $childfailures = [];
        $results = [];
        foreach ($node['children'] as $child) {
            $missing = [];
            $results[] = $this->evaluate_node($child, $userid, $instance, $missing, $enabled);
            if ($alternatives && count($missing) > 1) {
                $missing = [['message' => get_string('failureallof', 'local_enrolconditions'), 'children' => $missing]];
            }
            array_push($childfailures, ...$missing);
        }
        if (!$results) {
            $value = true;
        } else if ($node['op'] === self::OP_AND) {
            $value = in_array(false, $results, true) ? false : (in_array(null, $results, true) ? null : true);
        } else {
            $value = in_array(true, $results, true) ? true : (in_array(null, $results, true) ? null : false);
        }
        if ($node['negate'] && $value !== null) {
            $value = !$value;
        }

        if ($value !== true) {
            if ($node['negate']) {
                // The group itself is met, or cannot be decided: the explanations of its children do not apply.
                $message = $value === null
                    ? get_string('failureunknown', 'local_enrolconditions')
                    : get_string('failurenotgroup', 'local_enrolconditions');
                $failures[] = ['message' => $message, 'children' => []];
            } else if ($alternatives) {
                $failures[] = ['message' => get_string('failureoneof', 'local_enrolconditions'), 'children' => $childfailures];
            } else {
                array_push($failures, ...$childfailures);
            }
        }
        return $value;
    }

    /**
     * Evaluates a condition node.
     *
     * @param array $node
     * @param int $userid
     * @param stdClass $instance
     * @param array $failures Receives the explanation when the condition is not met.
     * @param array $enabled Enabled condition types, as keys.
     * @return bool|null Null when the condition is unknown.
     */
    protected function evaluate_condition(
        array $node,
        int $userid,
        stdClass $instance,
        array &$failures,
        array $enabled
    ): ?bool {
        $value = $this->condition_value($node, $userid, $instance, $enabled);
        if ($value === null) {
            $failures[] = ['message' => get_string('failureunknown', 'local_enrolconditions'), 'children' => []];
        } else if (!$value) {
            $failures[] = ['message' => $this->describe($node), 'children' => []];
        }
        return $value;
    }

    /**
     * Value of a condition node, negation included.
     *
     * A type that is not installed or is disabled is unknown: the administrator turned it off, so it
     * must not suspend, remove or reactivate anybody. Conditions provided through the hook have no
     * switch and are always enabled while their plugin is installed.
     *
     * @param array $node
     * @param int $userid
     * @param stdClass $instance
     * @param array $enabled Enabled condition types, as keys.
     * @return bool|null Null when the condition is unknown.
     */
    protected function condition_value(array $node, int $userid, stdClass $instance, array $enabled): ?bool {
        if (!isset($enabled[$node['type']])) {
            return null;
        }
        $condition = manager::get_condition($node['type']);
        if (!$condition) {
            return null;
        }
        try {
            $met = $condition->is_met($userid, $instance, $node['config']);
        } catch (\Throwable $e) {
            // A failing condition (for example, a broken query) is unknown: it never suspends anybody.
            debugging("Condition '{$node['type']}' failed: " . $e->getMessage(), DEBUG_DEVELOPER);
            return null;
        }
        return $node['negate'] ? !$met : $met;
    }

    /**
     * Explanation of a condition node that is not met.
     *
     * The explanation is built at login (enrol_check_plugins()) and on the enrolment page, so a
     * condition that throws here must not escape: it falls back to a generic text.
     *
     * @param array $node Condition node of an installed type.
     * @return string
     */
    protected function describe(array $node): string {
        try {
            $condition = manager::get_condition($node['type']);
            if ($node['negate']) {
                return get_string('failurenot', 'local_enrolconditions', $condition->get_description($node['config'], true));
            }
            return $condition->get_description($node['config'], false);
        } catch (\Throwable $e) {
            debugging("Condition '{$node['type']}' could not describe itself: " . $e->getMessage(), DEBUG_DEVELOPER);
            return get_string('failuredescription', 'local_enrolconditions');
        }
    }

    /**
     * Checks and normalises a node.
     *
     * @param mixed $node Decoded node.
     * @param string $path Position of the node, for error messages.
     * @param int $depth Depth of the node, the root being 1.
     * @param int $count Nodes seen so far.
     * @param string[] $errors Receives the errors.
     * @return array|null Normalised node, or null when invalid.
     */
    protected static function normalise_node($node, string $path, int $depth, int &$count, array &$errors): ?array {
        $where = $path === '' ? get_string('treeroot', 'local_enrolconditions') : $path;
        if (!is_array($node) || array_is_list($node) && $node !== []) {
            $errors[] = get_string('treebadnode', 'local_enrolconditions', $where);
            return null;
        }
        if (++$count > self::MAX_NODES) {
            $errors[] = get_string('treetoomanynodes', 'local_enrolconditions', self::MAX_NODES);
            return null;
        }
        $negate = $node['negate'] ?? false;
        if (!is_bool($negate)) {
            $errors[] = get_string('treebadnode', 'local_enrolconditions', $where);
            return null;
        }

        if (array_key_exists('type', $node)) {
            $type = $node['type'];
            $config = $node['config'] ?? [];
            if (
                !is_string($type) || !preg_match('/^[a-z][a-z0-9_]*$/', $type) || !is_array($config)
                    || array_diff(array_keys($node), ['type', 'negate', 'config'])
                    || !self::is_storable($config)
            ) {
                $errors[] = get_string('treebadnode', 'local_enrolconditions', $where);
                return null;
            }
            return ['type' => $type, 'negate' => $negate, 'config' => $config];
        }

        $op = $node['op'] ?? null;
        $children = $node['children'] ?? [];
        if (
            !in_array($op, [self::OP_AND, self::OP_OR], true) || !is_array($children) || !array_is_list($children)
                || array_diff(array_keys($node), ['op', 'negate', 'children'])
        ) {
            $errors[] = get_string('treebadnode', 'local_enrolconditions', $where);
            return null;
        }
        if ($depth > self::MAX_DEPTH) {
            $errors[] = get_string('treetoodeep', 'local_enrolconditions', self::MAX_DEPTH);
            return null;
        }
        $normalised = [];
        foreach ($children as $i => $child) {
            $childnode = self::normalise_node($child, ltrim($path . '.' . ($i + 1), '.'), $depth + 1, $count, $errors);
            if ($childnode !== null) {
                $normalised[] = $childnode;
            }
        }
        return ['op' => $op, 'negate' => $negate, 'children' => $normalised];
    }

    /**
     * Whether json_encode() can write a configuration, so that a tree that was read can always be stored again.
     *
     * JSON holds numbers PHP cannot write back (1e999 is read as infinity). The tree that carries one is invalid,
     * which refuses every enrolment, instead of being stored later as "no conditions".
     *
     * @param array $config
     * @return bool
     */
    private static function is_storable(array $config): bool {
        return json_encode($config, self::JSON_FLAGS, self::MAX_CONFIG_DEPTH) !== false;
    }

    /**
     * Copy of the tree with the configurations adapted for a restored course.
     *
     * Each condition decides through base::restore_config(); unknown types are kept as they are.
     *
     * @param bool $samesite Whether the backup comes from this site.
     * @return self
     */
    public function for_restore(bool $samesite): self {
        return new self(self::map_conditions($this->root, function (array $node) use ($samesite): array {
            $condition = manager::get_condition($node['type']);
            if ($condition) {
                $node['config'] = $condition->restore_config($node['config'] ?? [], $samesite);
            }
            return $node;
        }));
    }

    /**
     * Copy of the tree with every condition node passed through a function, keeping the groups.
     *
     * The function changes configurations only (the privacy providers remove a person from a list); the structure
     * is not checked again.
     *
     * @param callable $callback Receives a condition node (type, negate, config) and returns it changed.
     * @return self
     */
    public function with_conditions(callable $callback): self {
        return new self(self::map_conditions($this->root, $callback));
    }

    /**
     * Applies a function to every condition node, keeping the groups.
     *
     * @param array $node
     * @param callable $callback Receives a condition node and returns it changed.
     * @return array
     */
    protected static function map_conditions(array $node, callable $callback): array {
        if (isset($node['type'])) {
            return $callback($node);
        }
        $node['children'] = array_map(
            fn(array $child): array => self::map_conditions($child, $callback),
            $node['children'] ?? []
        );
        return $node;
    }

    /**
     * Calls a function for every node, depth first.
     *
     * @param array $node
     * @param callable $callback Receives the node and its path.
     * @param string $path
     */
    protected static function walk(array $node, callable $callback, string $path = ''): void {
        $callback($node, $path);
        foreach ($node['children'] ?? [] as $i => $child) {
            self::walk($child, $callback, ltrim($path . '.' . ($i + 1), '.'));
        }
    }
}
