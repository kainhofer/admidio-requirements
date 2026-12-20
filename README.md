# Admidio Requirements Plugin — track recurring requirements and the activities that fulfil them

A third-party plugin for Admidio 6.0 and later that tracks recurring requirements members have to
fulfil — continuing professional development (CPD), security training, recurring certifications or
examinations — and the activities (courses, seminars, examinations) that count towards them.

Members enter their activities and the credits each one earns. For the running and the previous periods
the plugin shows whether the requirements that apply to their roles are met. Reviewers check what was
claimed and can correct the accepted credits.

## Installation

As administrator, go to Admidio's plugin manager (Admidio 6.0 or later and PHP 8.2 or later required),
select "Add plugin" and upload the plugin ZIP file, then enable the plugin. The ZIP is built from a
checkout of this repository in `plugins/requirements` of an Admidio installation:

```
php admidio plugin:archive requirements
```

The tables are created when the plugin is installed (`db_scripts/install.sql`). Uninstalling removes the
preferences, and the tables too if you choose so (`db_scripts/uninstall.sql`). The plugin has pages and
therefore an own menu entry; its texts are available in English and German (both the informal and the formal form).

## What it does

* **Providers:** the organisations that offer training. An activity keeps the provider's name even if
  the provider is deleted later.
* **Activities:** a member records a course, seminar or examination with its dates, location,
  attendance, a link and comments. An activity is a *draft* until the member *submits* it for review;
  a submitted activity can be *withdrawn*. A normal member sees only their own activities.
* **Credits:** one activity can earn credits for several requirements, for example 6 CPD and 3 security
  credits, each assigned to a period. A reviewer's accepted value overrides the claimed one; an accepted
  value of 0 therefore means "nothing accepted".
* **Requirement types:** a name, a description and a period: a number of calendar units (year, quarter,
  month or week), or a period that recurs after the last fulfilment. If a member qualifies through
  several roles, the type decides whether the highest, the lowest or the sum of the role obligations
  applies.
* **Role rules:** the credits a role has to earn for a requirement type, with optional validity dates
  so that a changed requirement does not apply to older periods. A rule demands either the full amount
  or an amount pro rata to the membership, counted by month, week or day. Earlier periods use the
  historical role memberships of Admidio.
* **Requirements page:** one page for the organisation's requirements and the member's own.
  Administrators define the organisation's requirements and role rules there; a member sees, read-only,
  those that apply to them through their current roles.
* **Own requirements and own targets:** every member defines requirements of their own, for example the
  training obligation of their employer, with a target and the day it applies from. A member can also
  set an own target for a requirement of the organisation that no role of theirs carries - an IDD
  requirement, say, that the organisation books credits to for everybody who attends a course but that
  only some members need for their job. Both are calculated like the organisation's requirements and
  appear in the member's overview. Other members never see them, administrators only as credits on the
  member's activities, and the review and the command line leave them out.
* **Fulfilment overview:** above the activity list, for each applicable requirement the credits earned
  against the credits required, for the running period and a configurable number of previous ones,
  with buttons to page back to earlier periods. A requirement that recurs after its last fulfilment
  shows each renewal as the window it is valid for.
  The same overview is available as a widget of the overview page, with its own setting for who sees
  it and how many previous periods it shows.
* **Review:** optional, switched on in the settings. Each requirement has a review mode: no review;
  optional, on request of the member; approval required, on submission or for every activity;
  submission of each finished period by a deadline; or audits that only the reviewers start. A
  reviewer decides per credit - accepted amount, status (accepted, partially accepted, not accepted,
  clarification needed) and a comment. In the approval modes a credit counts once accepted and is
  shown as pending until then. Members submit activities or periods, share what a reviewer asked for,
  answer questions and ask for a new decision; reviewers work on the review page, which lists what
  needs review, what was requested, who has not submitted and what is overdue, saves each row on its
  own and shows each activity read-only in a pop-up. Reviewers are roles and/or members; administrators
  of the plugin are not reviewers by being administrators. Reviews are mailed to the member and the
  reviewer. Without reviews the page lists the coverage of every member per requirement and period.
* **Import:** a wizard reads a CSV or spreadsheet of activities and their credits (file, column
  mapping, preview, import, result). Rows that were imported before are recognised; you choose
  whether they are skipped, imported again, or update the existing activity. A row with a source key
  is recognised by that key within the organisation; a row without one by the same member, title and
  begin date (MySQL and MariaDB compare the title without regard to upper and lower case). An update
  changes the filled-in cells only. It never changes the member or the source key, and without a
  source key the title and begin date stay too. A row matching several activities, or an activity of
  another member, is reported instead of updated.
  Administrators may import the activities of all members. A row can also belong to someone who has
  left the organisation, if they were a member on the activity's begin date. A name that matches no
  member exactly is looked up again: umlauts and accents may be written differently ("Juergen" or
  "Jurgen" for "Jürgen", "ss" for "ß", "c" for "č"), and the file may give only some of the first
  names ("Anna Muster" for "Anna Maria Muster"). A member is taken only if exactly one matches. The
  preview marks such rows, and the option can be switched off. Of several members with the same name,
  the only one who is a member now or was one on the activity's begin date is taken; an old account
  of the same person is therefore no obstacle.
  The preview and the result list the rows with errors first, grouped by problem: a name no member
  has is listed once with all its rows and with members of a similar name, members who share a name
  are listed with their periods of membership, and each member is shown with the values of the
  profile fields the import identifies members by (a member number, say). What the other member
  columns of a failed row found is shown with it, and a name that several members share is settled
  by a member number that names one of them. On the preview, a row that failed on its member can be
  assigned one of the members suggested for it, without starting over. The failed rows can be
  downloaded as a CSV file, to be corrected and imported again.
* **Certificate files:** optionally members attach the certificate they received to an activity. The
  files are stored below `adm_my_files/` and can only be read through the plugin, which checks the
  permission.
* **Change history:** all tables write to Admidio's change history.
* **Command line:** the organisation's requirements, activities, credits, imports and reports are also
  available as `admidio requirements:…` commands. Own requirements and own targets, and the review page
  (requesting, sharing, answering and finishing reviews) are only available on the web:

  | Commands | Purpose |
  |---|---|
  | `provider-add`, `-list`, `-update`, `-delete` | providers |
  | `activity-add`, `-list`, `-update`, `-submit`, `-delete` | activities; `activity-submit --review` submits one's own activity for review |
  | `credit-set`, `credit-delete` | the credited periods of an activity; `credit-set` also records a reviewer's decision on a credit under review |
  | `file-add`, `-list`, `-remove`, `files-gc` | certificate files; `files-gc` reports orphans and deletes them with `--commit` |
  | `requirement-add`, `-list`, `-update`, `-delete` | requirement types, including the parent requirement and the review mode |
  | `rule-add`, `-list`, `-update`, `-delete` | role rules |
  | `report` | the coverage of a period, optionally with the contributing activities |
  | `import` | the import; it only reports what would happen unless `--commit` is given |

## Settings

*Administration → Preferences → Contents → Requirements*

| Setting | Default | Meaning |
|---|---|---|
| Plugin access | Logged in user | Who may use the plugin; *Disabled* switches it off. |
| Member activity editing | Always | Members may always edit and delete their own activities, or only drafts. Administrators can always review and correct records. |
| Default pro-rata basis | Month | The granularity preset for newly created pro-rata role rules. It is stored on each rule, so a later change does not reinterpret old rules. |
| Previous periods in the overview | 4 | How many periods before the running one the fulfilment overview shows. |
| Allow certificate files | off | Lets members attach certificates to activities. |
| Files per activity | 5 | |
| Maximum file size (MiB) | 10 | The server's own upload limit still applies. |
| Allowed file types | pdf,jpg,jpeg,png | Comma-separated; only pdf, jpg and png can be stored. |
| Total storage (MiB) | 0 | The size of all certificates of the organisation; 0 means no limit. |
| Reviews | off | Switches the review of activities on; off hides everything review-related. |
| Reviewer roles, Reviewers | – | Roles and/or individual members who review. |
| Choice of reviewer | configured reviewers | Whether a review goes to all configured reviewers, to one of them picked by the person submitting or requesting it, or to any member or role (peer review). |
| Editing during a review | locked | Whether a member may change an activity while a credit of it waits for a decision. |
| Editing after a decision | allowed | Whether a member may change an activity once its credits are decided; the decision stays either way. |
| Review mails | on | Mails to the member and the reviewers about submissions, requests, decisions and finished reviews. |

## Database

`req_providers`, `req_activities`, `req_requirement_types`, `req_requirement_role_rules`,
`req_activity_credits`, `req_activity_files` and `req_reviews`, with the table prefix of the installation.

## Tests

`tests/Unit`, `tests/Integration` and `tests/Cli` run with the Admidio suite, e.g.

```
php vendor/bin/phpunit plugins/requirements/tests
```
