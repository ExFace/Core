# [deprecated] Roadmap: ReadData can join with task data

> [!WARNING]
> **Deprecated:** this approach was revoked. Merging unsaved user input into refreshed data is done in the
> front-end by the `DataSpreadSheet` instead - see [Lazy refresh with user data](../Lazy_refresh_with_user_data/index.md)
> for the reasons. The page is kept as a record of the attempt.

This page describes the problem, the goal and the open questions. The technical solution is described in the
[implementation plan](Implementation_plan.md).

## Problem

We have a new use case for merging data loaded from the server with data that is currently held in the frontend of the user.

Imagine a report in a business application. Besides its own data and references, there are many data sets to be filled out
by the user. Those data sets have different prerequisites. Some are empty tables that collect new entries with every
addition by the user. Others are prefilled tables, where specific cells are to be filled out by the user.

Most of these data sets reference the same source as the report itself. For example, a report can be related to one or
multiple `Location`s. Almost every data set in that report needs to specify, which `Location` it relates to. An event
must be assigned to one of the `Location`s of the report it belongs to.

Currently, the user can add a new `Location` to a report right in the edit dialog. When this happens, all data sets
related to the report and its `Location`s need to be refreshed. The workaround was to save the whole report and reload the
data sets from the server. This is not a good user experience: the user gets no feedback on why the report is saved,
and if required fields are still empty, the user cannot add the `Location` at all. They must go back, fill out the
required fields, save the report and then add the `Location` again.

The new approach is to merge the data that is currently in the user's frontend with the data loaded from the server
after a refresh. No save is needed and the user stays in the edit dialog. The data sets are updated with the new
`Location` without losing any unsaved changes.

For empty `DataSpreadSheet`s this almost works already, because they do not reload while there are unsaved changes.
Prefilled `DataSpreadSheet`s that the user already edited need to receive the new rows from the server and merge them
with the unsaved values.

## Purpose and scope

- Read data from the server and join it with the input data currently held in the frontend.
- The new `join_data_sheet` property tells, where the task data is stored - e.g. `"[#~task:prefill#]"`. The placeholder
  is resolved to a data sheet.
- The data sheet is sent to the server as a task parameter and joined with the result of the read operation.
- Matching works like for any other join with `join_on_columns`.
- If no match is found for a server row, the row is new and is added to the result.
- An automatic join (without `join_on_columns`) is out of scope.
- Which task data columns are kept in the result and which columns of the server data are kept is defined in the
  `join_data_sheet_mapper` of the join.

## Discussion

The [implementation plan](Implementation_plan.md#step-5---join-keys-and-merge-rules-datajoinmapping--datasheetjoinrules)
answers the following questions:

- If a row of the task data finds no match in the server data, is it removed from the result? **Yes** for a `left`
  join - the server is the source of truth. A `right` join keeps it. It is configured by the `join` property.
- Is the task data join read from the server like other joins? **No.** A join with task data uses the data sheet
  from the placeholder and never reads it again. Normal joins in the same `ReadData` still read from the server, so both
  kinds can be combined.
- Is a `join_data_sheet_mapper` needed? **Yes**, it lists the columns, that may overwrite the server values. Without a
  mapper, the whole task data sheet overwrites matched rows (except for the keys).

## Open questions

- **Prefill from the browser:** the prefill sheet is sent by the browser, so it can be manipulated. A crafted request could
  name any `object_alias`, add filters and omit `user_input`. Because the join sheet is then not treated as user input,
  `DataJoinMapping` reads it via `dataRead()` - effectively letting the client choose, what is read and merged into the
  result. Data policies still apply, so this does not bypass security, but the client should not decide this.
  Possible mitigations:
  - Accept a prefill join sheet only if its object is the from-object of the join mapper.
  - Ignore filters, sorters and aggregators of join sheets coming from the client.
  - Treat every join sheet from `[#~task:...#]` as user input, regardless of its flag.
- Should unmatched user rows (rows created in the UI) really be removed? See the
  [implementation plan](Implementation_plan.md#open-questions) for this and other open questions of the technical
  solution.

## Example data

The examples use the following objects: `my.App.PLANNED_EVENT` (events), `my.App.EVENT_TYPE` (kinds of events, e.g. "Kickoff"
or "Start") and `my.App.LOCATION_TO_REPORT` (locations assigned to a report).

### Task data from the frontend

This data sheet is currently in the frontend of the user and is sent to the server as a task parameter. Three rows
are shown: one existing event with changed values and two new events.

```JSON
{
  "rows": [
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Kickoff",
      "ModifiedOn": "2026-11-26 20:04:55.000",
      "Id": 1006,
      "DateKind": "PLAN",
      "Name": "Kickoff-Site-B",
      "StartDate": "2026-11-27 00:00:00.0000000",
      "EndDate": "2026-11-27 00:00:00.0000000",
      "Description": "New description",
      "EventType": 1000,
      "Location": 1053,
      "_PLAN_": "PLAN"
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Start",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": "2026-12-27 00:00:00.0000000",
      "EndDate": "2026-12-27 00:00:00.0000000",
      "Description": "Input entry 1",
      "EventType": 1007,
      "Location": 1053,
      "_PLAN_": "PLAN"
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Finish",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": "2026-11-28 00:00:00.0000000",
      "EndDate": "2026-11-28 00:00:00.0000000",
      "Description": "Input entry 2",
      "EventType": 1008,
      "Location": 1053,
      "_PLAN_": "PLAN"
    }
  ]
}
```

The `StartDate`, `EndDate` and `Description` are editable by the user.

### Server data

The result of the `ReadData` with its server joins - one row for every combination of event type and location of the
report. The user has just added the location `Site A`, so the server delivers rows for it too.

```JSON
{
  "rows": [
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Kickoff",
      "ModifiedOn": "2026-11-26 20:04:55.000",
      "Id": 1006,
      "DateKind": "PLAN",
      "Name": "Kickoff-Site-B",
      "StartDate": "2026-11-27 00:00:00.0000000",
      "EndDate": "2026-11-27 00:00:00.0000000",
      "Description": "Old description",
      "EventType": 1000,
      "Location": 1053,
      "_PLAN_": "PLAN"
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site A (SITE_A)",
      "EventType__LABEL": "Kickoff",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1000,
      "Location": 1051
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site A (SITE_A)",
      "EventType__LABEL": "Start",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1007,
      "Location": 1051
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Start",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1007,
      "Location": 1053
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site A (SITE_A)",
      "EventType__LABEL": "Finish",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1008,
      "Location": 1051
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Finish",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1008,
      "Location": 1053
    }
  ]
}
```

### Matching rules

The `join_on_columns` of the task data join use `ReportId`, `Location`, `EventType` and `DateKind` as match conditions.

### Expected result

Rows with a match keep the user's values for the columns of the mapper. Rows without a match come from the server as
they are. The row for `Site A` + `Kickoff` is not part of the user's data but is part of the server data, so it
is added.

```JSON
{
  "rows": [
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Kickoff",
      "ModifiedOn": "2026-11-26 20:04:55.000",
      "Id": 1006,
      "DateKind": "PLAN",
      "Name": "Kickoff-Site-B",
      "StartDate": "2026-11-27 00:00:00.0000000",
      "EndDate": "2026-11-27 00:00:00.0000000",
      "Description": "New description",
      "EventType": 1000,
      "Location": 1053,
      "_PLAN_": "PLAN"
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site A (SITE_A)",
      "EventType__LABEL": "Kickoff",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1000,
      "Location": 1051
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Start",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": "2026-12-27 00:00:00.0000000",
      "EndDate": "2026-12-27 00:00:00.0000000",
      "Description": "Input entry 1",
      "EventType": 1007,
      "Location": 1053,
      "_PLAN_": "PLAN"
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site A (SITE_A)",
      "EventType__LABEL": "Start",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1007,
      "Location": 1051
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site B (SITE_B)",
      "EventType__LABEL": "Finish",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": "2026-11-28 00:00:00.0000000",
      "EndDate": "2026-11-28 00:00:00.0000000",
      "Description": "Input entry 2",
      "EventType": 1008,
      "Location": 1053,
      "_PLAN_": "PLAN"
    },
    {
      "ReportId": 100,
      "Location__LABEL": "Site A (SITE_A)",
      "EventType__LABEL": "Finish",
      "ModifiedOn": null,
      "Id": null,
      "DateKind": "PLAN",
      "Name": null,
      "StartDate": null,
      "EndDate": null,
      "Description": null,
      "EventType": 1008,
      "Location": 1051
    }
  ]
}
```

If a row of the task data is no longer present in the server data (e.g. the event type was removed from the report), it is
removed from the merged result, because the server data is the source of truth. The user needs to save the data
before the refresh or change the row to match the expected result.

## Framework context

- `joins` are already implemented in `ReadData` - see [ReadData joins](../../Creating_UIs/ReadData_joins.md).
- A first sketch of the idea was committed as `NEW task parameters as placeholders in ReadData joins property + DOCS updated`
  (`daee83edc29537b0da08cba67345ef54cf215d33`).
- The `join_data_sheet_mapper` defines, which task data columns are mapped to the result data on a match.

## UXON configuration with the task data join

The first join reads all planned events from the server, the second one merges the user's input into them.

```JSON
{
	"alias": "exface.Core.ReadData",
	"joins": [
		{
			"join": "right",
			"join_on_columns": [
				{
					"left": "ReportId",
					"right": "ReportId"
				},
				{
					"left": "EventType",
					"right": "EventType"
				},
				{
					"left": "Location",
					"right": "Location"
				}
			],
			"join_on_filters": [
				{
					"left": "ReportId",
					"right": "EventTypeRule__ReportType__ReportId"
				}
			],
			"join_data_sheet_mapper": {
				"from_object_alias": "my.App.EVENT_TYPE",
				"to_object_alias": "my.App.PLANNED_EVENT",
				"inherit_columns": false,
				"column_to_column_mappings": [
					{
						"from": "Id",
						"to": "EventType"
					},
					{
						"from": "DateKind",
						"to": "DateKind"
					}
				],
				"filter_to_column_mappings": [
					{
						"from": "EventTypeRule__ReportType__ReportId",
						"to": "ReportId"
					}
				],
				"joins": [
					{
						"join": "inner",
						"join_on_columns": [
							{
								"left": "ReportId",
								"right": "ReportId"
							}
						],
						"join_on_filters": [
							{
								"left": "ReportId",
								"right": "ReportId"
							}
						],
						"join_data_sheet_mapper": {
							"from_object_alias": "my.App.LOCATION_TO_REPORT",
							"to_object_alias": "my.App.PLANNED_EVENT",
							"inherit_columns": false,
							"column_to_column_mappings": [
								{
									"from": "ReportId",
									"to": "ReportId"
								},
								{
									"from": "Location",
									"to": "Location"
								}
							]
						}
					}
				]
			}
		},
		{
			"join_data_sheet": "[#~task:prefill#]",
			"join": "left",
			"join_on_columns": [
				{
					"left": "ReportId",
					"right": "ReportId"
				},
				{
					"left": "EventType",
					"right": "EventType"
				},
				{
					"left": "Location",
					"right": "Location"
				},
				{
					"left": "DateKind",
					"right": "DateKind"
				}
			],
			"join_data_sheet_mapper": {
				"from_object_alias": "my.App.PLANNED_EVENT",
				"to_object_alias": "my.App.PLANNED_EVENT",
				"column_to_column_mappings": [
					{
						"from": "StartDate",
						"to": "StartDate"
					},
					{
						"from": "EndDate",
						"to": "EndDate"
					},
					{
						"from": "Description",
						"to": "Description"
					}
				]
			}
		}
	],
	"output_mapper": {
		"to_object_alias": "my.App.PLANNED_EVENT",
		"column_to_column_mappings": [
			{
				"from": "'PLAN'",
				"to": "DateKind"
			}
		]
	}
}
```

A constant like `DateKind = 'PLAN'` must be produced before the task data join if it is used as a key. The `output_mapper` is
too late for that - see [step 6 of the implementation plan](Implementation_plan.md#step-6---produce-join-keys-before-the-user-input-join-configuration-only)
for the solution.
