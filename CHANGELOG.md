# Changelog

All notable changes to the Enrolment conditions plugin will be documented in this file.

## Unreleased

### Security
- An empty nested group no longer counts as met: *Any of these* with a condition and an empty group admitted everybody. A nested group without conditions is now evaluated as if it were not there, a tree made only of such groups has no conditions (unknown when one of them, or the root above them, is negated), and a save that adds one is refused. An instance that already stores one can still save its other fields.
- The condition editor no longer replaces a saved tree it cannot read by an empty one, which the next save stored as "no conditions". It says that the conditions cannot be read and leaves them alone until *Replace the conditions* is pressed.
- A tree with a number JSON cannot write back (`1e999`), or a configuration nested over 64 levels, is invalid, so nobody enrols; it used to be stored as "no conditions" by a restore or a privacy erasure. `tree::to_json()` throws instead of returning an empty string.
- `enrolcond_date` without dates, or with an end that is not after the start, and `enrolcond_profile` with an unknown operator or without the value its operator needs, are unknown: a damaged or crafted backup could make them met by everybody. `enrolcond_coursecompleted` and `enrolcond_courseenrolled` are unknown for the site course.

### Fixed
- Deleting a course or a cohort no longer suspends or removes the participants of the courses that depend on it. A course marked for deletion counts as missing from the moment core marks it, and somebody found "not enrolled" or "not completed" in a course that a restore is replacing is unknown. A re-check on events that ends that way is queued again, 5 minutes later and then at growing intervals up to an hour, until the restore ends or, when it was abandoned, for a day: an instance that re-checks only on events still acts on who left. Before it suspends, removes or records a failure, the enforcer forgets what the process learnt about which records exist and evaluates the conditions twice.
- The map of observed events can no longer be stored by one node after another node purged it: its key carries a revision, and the map is purged again once the transaction that changed an instance commits.
- `enrolcond_sqlquery`: a long cron process no longer reuses a list beyond the time set in *Keep results for*. With 0 the query runs on every check, except that one process reuses a result for up to 5 seconds.
- The explanation shown to a user who may not enrol lists every item by what it asks for. A group marked *Must not be met* said "You meet a group of conditions that must not be met.", which read as the opposite under "these conditions are not met", and said it even when one of its conditions could not be checked; that case now says that a condition can no longer be checked.
- An *All of these* group inside an *Any of these* group is explained as one alternative, "All of the following:" with its conditions below. They were listed among the alternatives, as if one of them were enough, and an *Any of these* group that holds only such a group said that one was enough too.
- On a site with database read replicas, the enforcer and the re-checks on events read the tables they decide on from the primary database.

### Changed
- An observed event queues a re-check only when its user is enrolled in an enabled instance that re-checks on events, instead of for every user of the site.
- `enrolcond_sqlquery`: new setting *Maximum usernames in a list* (`maxusernames`, default 500,000). **A list longer than that is now unknown**: new enrolments through it are refused and existing ones no longer re-checked until the query is narrowed or the limit raised. The settings page refuses such a query when it is saved. A raised limit counts at once, without waiting for *Keep results for*.
- The help of *When the conditions are no longer met* says that reactivating an enrolment by hand is not an exception to the conditions.
- Version 2026122401.
- Release zips and GitHub downloads now carry `lang/pt_br`, with every other language in the
  repository: many sites install straight from GitHub. The package for the Moodle plugins
  directory stays English-only and is built apart.

### Added
- `\local_enrolconditions\condition\base::get_tables()`, the tables a condition reads. Conditions provided by other plugins may override it.
- `\local_enrolconditions\local\enforcer::has_enrolment_in_mode()`, `enforcer::has_restore_pending()` and `enforcer::read_from_primary()`.

## 1.2.0+uai.4 - 2026-12-01

### Fixed
- `$plugin->requires` is 2026100500, Moodle 5.3.0, instead of 2026100200, a 5.3 pre-release build: the plugin claims only 5.3 (`$plugin->supported = [503, 503]`), so it now refuses a pre-release site it never claimed. Version 2026120100.

### Changed
- `tests/marketplace_readiness_test.php` follows the fleet template again, which adds three checks: every string the plugin names exists in `lang/en`, `lang/pt_br` has the same keys and placeholders, and `$plugin->requires` falls in the lowest supported branch.

## 1.2.0+uai.3 - 2026-11-27

### Fixed
- `\enrolcond_userfile\task\cleanup_files` deleted a file that only a stored value it could not evaluate named (a tree that does not validate, kept by a restore, or an instance of an enrolment method that is no longer installed). A file is now deleted only when every stored value of its course was read and none names it: such a value keeps the file, a value that names a file but cannot be read (also when the key is escaped, as in a value encoded twice), or a method that cannot be asked for its tree, keeps every file of the course for that run, and the run prints how many courses were kept.

## 1.2.0+uai.2 - 2026-11-23

### Security
- Reach rule: the editor never names more courses than it checked (a list over 50 courses is refused with *Choose at most 50 courses*), a missing course or cohort and one the user may not reference get the same `noaccess` answer on every door for a new or changed node (the reach check runs before the validation of the configuration, so the editor is no existence oracle), a stored node whose record is gone still gets `missingcourse` or `missingcohort`, and a course reachable only through an enrolment must be visible to the user, as core's course selector requires.
- The summary of a new node is built only from a valid configuration.
- `enrolcond_userfile`: a new node may reference only a file its own user uploaded through the dialog and that no stored tree uses.
- `enrolcond_userlist`: listed users are found, exported and erased by the privacy provider (a deleted account too, through the md5 core keeps of the username). The erasure writes the tree back through the new optional interface `\local_enrolconditions\tree_writer`, which an enrolment method implements to let the engine erase usernames from its stored trees; a method without it keeps its trees as they are.

### Changed
- `enrolcond_userlist` privacy: a stored value that is valid JSON but not a valid tree (a restore keeps one) is searched and erased by walking the decoded value, and `manager::get_invalid_trees_with_type()` returns such values; `enrolcond_userfile` matches names through the shared `usernames::names_any()`. An empty list of usernames is documented as unknown. `enforcer::is_acting()` is removed (use `is_acting_on()`).
- The enforcer reads the instance again under the lock, so a tree, action or status a teacher changed during a periodic run is respected, and a deleted or disabled instance acts on nobody.
- The enforcer records only its own write of the row it acts on, and stays correct when another plugin writes an enrolment, or runs the enforcer, inside that write.
- Ownership of a suspension has one definition, shared with the hook.
- The periodic task logs the count of each outcome and how many enrolments could not be checked.
- File clean-up of `enrolcond_userfile` reads the references again before each deletion and forgets the cached list of a deleted file.
- `enrolcond_cohort`, `enrolcond_coursecompleted`, `enrolcond_courseenrolled`, `enrolcond_userfile` and `enrolcond_userlist` require `local_enrolconditions` 2026112301.

### Fixed
- An event for a user whose re-check task is already running is queued again (a slot in the task data), so core's de-duplication no longer loses it.

### Added
- `\local_enrolconditions\tree_writer`, the optional interface through which the engine writes a method's condition tree back to erase usernames; it never validates for the current user.
- Tests for sixteen guards that no test held, and a mutation spec (`mutations/`, kept out of the package).

## 1.2.0+uai.1 - 2026-11-23

### Added
- Setting *Time limit of a periodic check* (`checktimelimit`, default one minute): each run of the scheduled task re-checks chunks of *Enrolments per chunk* until the limit is spent or the cycle is complete.
- Scheduled task *Delete the condition records of enrolments that no longer exist* (daily), for deletions that fire no event.
- Ad hoc task `\local_enrolconditions\task\recheck_user`, which runs the re-checks on events.
- `tree::validate()` takes the course context and the stored tree: every condition that is new or changed is asked `base::check_access()`; conditions stored unchanged are not asked again.
- `tree::evaluate()` without explanations (`$explain = false`), which stops at the first child that decides a group.
- `enforcer::check_periodic()`, `enforcer::get_open_states()` and the outcomes `skipped` and `error`.

### Changed
- Re-checks on events no longer run in the request that raised the event: the observer only queues one ad hoc task per user (identical pending requests collapse), and changes made by these tasks queue further ones at most five levels deep, so two instances that depend on each other can no longer flip each other without end.
- The periodic check visits the instances by id and their enrolments by user id, so each query is served by the unique index without a sort; the position (`periodicposition`, "instance id,user id") replaces `periodiccursor`, which the upgrade deletes.
- The enforcer decides every change under a lock per user enrolment, on the row and the records read again under it, and writes the status and its record in one transaction. A check with nothing to change takes no lock.
- Only the enforcer's own change applied by core is recorded: a suspension someone else made first is never taken over, and a reactivation someone else made first closes the record without a *reactivated* event.
- The enforcer evaluates without explanations and builds the failure text only when it records a new action.
- The cache of observed events is purged only for enforceable methods and has no static acceleration; the state records are deleted on unenrolment only for enforceable methods.
- `enforcer::check_batch()` was replaced by `enforcer::check_periodic()`.

- `enrolcond_userfile`: every save of the condition dialog stores the file under a new item id, never a posted one, and the clean-up task finds the files in use through every enforceable method, not through `enrol_conditional`'s column.
- `enrolcond_userlist` and `enrolcond_userfile`: a restore from another site comes back without the list or the file, so the condition is unknown until a teacher supplies one.
- `enrolcond_userlist`: the privacy provider declares the typed usernames as configuration data of the enrolment instance; lookups use a keyed array.
- `enrolcond_sqlquery`: one cache entry per list when its query has no `:courseid`; one request refreshes an expired entry under a lock while the others serve the old one; an entry lives a day at most. The setting texts say that the keyword check is a guard against mistakes, not a security boundary, and that every teacher who can configure an instance can use every list.
- `enrolcond_profile`: the field help warns that a field the user can edit is self-declared and that the outcome tells the teacher whether a participant's field matches.
- Enabling or disabling a condition type purges the cache of observed events on every node.
- The tests of the condition subplugins live in the plugin's own suite (`tests/condition/`), the only one the plugin CI runs.
- Help texts rewritten (what the setting is, its options by label, when to use each one, an example); Brazilian Portuguese strings added for the plugin and every condition (kept out of the package).
- Fleet standards: literal string identifiers, no `html_writer`, `MOODLE_INTERNAL` guards where they belong, privacy compliance asserted for all nine components, a test that every condition's description is escaped, licence files, `uaiblaine/moodle-workflows` CI.

### Security
- A condition a teacher adds or changes may name only courses they can see and cohorts they may use in the course (`base::check_access()`); the condition dialog and the editor never show the name of anything else, and a condition already stored stays editable.
- The condition dialog asks the configuration capability of the enrolment method it is opened for, requires the instance to belong to the course and refuses disabled condition types.
- `enrolcond_userfile`: privacy requests find and erase users whose account was already deleted (matched through the MD5 of the username that core keeps), and drop the cached list of the old file content; a condition cannot reference a file another stored condition uses.

### Fixed
- The cohort, completed course, enrolled in a course and user profile conditions are unknown, not "not met", when the cohort, a course or the custom profile field they name was deleted, or after a restore from another site left the id at 0: re-checks no longer suspend or remove the participants, and a negated condition no longer lets everybody in. The existence of those records is looked up once per request.
- A condition type disabled by the administrator is unknown, as documented: it no longer suspends, removes or reactivates anybody.
- A condition whose description throws no longer escapes into the login; a generic text is shown instead.
- An enrolment whose check throws no longer stops the periodic check, a login or a task: it is reported and the next one goes on.
- An observer fault (including a PHP `Error`) no longer aborts the request that raised the event.
- Older duplicate open records of an enrolment are all closed together.

## 1.2.0 - 2026-11-21

### Added
- Condition `enrolcond_courseenrolled`: users enrolled in other courses (at least one or all of them, up to 50), optionally only active enrolments; re-checked on `user_enrolment_created`, `user_enrolment_updated` and `user_enrolment_deleted`.

## 1.1.0 - 2026-11-18

### Added
- Interface `\local_enrolconditions\enforceable`: any enrolment method that implements it gets the re-checks of existing enrolments (at login, in the scheduled task and on the events observed by the conditions), the action when the conditions are no longer met (nothing, suspend or remove) and the reactivation of the enrolments suspended by the enforcer.
- Enforcer `\local_enrolconditions\local\enforcer`, observers, scheduled task *Re-check the conditions of existing enrolments* and cache of observed events, moved from `enrol_conditional` and made generic.
- Table `local_enrolconditions_state`, with the enrolment method of each record, and its Privacy API provider.
- Events `user_enrolment_suspended`, `user_enrolment_reactivated` and `conditions_not_met`, with the enrolment method in `other['enrol']`.
- Form helper `\local_enrolconditions\output\enforcement_form` for the action, the reactivation and the check modes.
- Settings page *Re-checks* with *Enrolments per periodic check*.
- Documentation: *Using the engine from another enrolment method*.

## 1.0.1 - 2026-11-18

### Changed
- README and documentation point to the repository renamed to `moodle-by-kelsoncm/moodle-local_enrolconditions`.
- New documentation site; the README shows the plugin icon and screenshots.
- The documentation folder (`docs/`) stays out of the plugin ZIP.

### Fixed
- The PHPDoc of `base::get_events()` says that `enrol_conditional` observes every event, so condition plugins need no `db/events.php` for them.

## 1.0.0 - 2026-11-09

### Added
- Subplugin type `enrolcond` (folder `condition/`) with plugin info, enable/disable and settings pages.
- Base class `\local_enrolconditions\condition\base` and `\local_enrolconditions\condition\manager`.
- Hook `\local_enrolconditions\hook\collect_conditions`, so other plugins can provide conditions.
- Condition management page under *Site administration > Plugins > Enrolments*.
- Conditions `enrolcond_date` (period), `enrolcond_profile` (standard or custom profile field), `enrolcond_cohort` (cohort member, re-checked on cohort membership events) and `enrolcond_coursecompleted` (another course completed, re-checked on `course_completed`).
- Conditions `enrolcond_userlist` (usernames typed in the condition), `enrolcond_userfile` (CSV or text file kept in the course, replaceable, with a daily cleanup of unused files and a privacy provider) and `enrolcond_sqlquery` (lists defined by administrators as SELECT queries returning `username`, cached, never run inside an open transaction).
- A condition that throws an exception is unknown: it blocks new self enrolments and never suspends.
- `base::config_to_form_data_in_context()` and `base::config_after_submission()`, for conditions that keep data outside their configuration.
- `base::restore_config()` and `tree::for_restore()`: on restores from another site, the cohort and course completed conditions point to nothing and fail until edited.
