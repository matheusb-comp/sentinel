# Project Rules Index

Before planning or editing, check every row for a glob matching the file's path and read every matching rule file. A file may match multiple rows.

| Applies to | Rule file |
| --- | --- |
| app/Actions/Alarms/** | .ai/rules/alarms.md |
| app/** | .ai/rules/app.md |
| ** | .ai/rules/general.md |
| database/migrations/** | .ai/rules/migrations.md |
| tests/** | .ai/rules/tests.md |

Running a command is not editing a file, so nothing above fires for it. Before
running the Postgres suite (`phpunit.postgres.xml`, about 165 seconds), the
default is **not** to: the criterion is in `.ai/rules/tests.md`.
