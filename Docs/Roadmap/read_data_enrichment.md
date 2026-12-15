# Read Data enriched

Core configuration and behavior are documented in [ReadData joins](../Creating_UIs/ReadData_joins.md).
The client-specific editing and saving workflow still requires application-level validation.

We have a new use case for a data enrichment feature. The idea is to allow users to read data from external sources and enrich their existing datasets with additional information.

The use case we have wants to use this feature as a template possibility. They have an object related to the object we want the user to save data for, but these entries should be enriched with additional information from the master data of the system. 
We want to be able to define a read data for one datasheet that is able to join data from multiple other sources and merge them into a enriched result sheet. The user then receives the result as for example a DataSpreadSheet he needs to fill out and saves.

# Purpose and Scope
- Read data from multiple sources and enrich the current datasheet with the result. 
  - New join property on ReadData that creates the DataJoinMapping for the DataSheet.
- The Join logic itself should cover:
  - Load existing data and merge with enriched data template structures.
  - Match rows by one or more keys according to the on configuration.
  - Handle unmatched rows according the joins on and filter configuration. (left, right, inner)
  - Handle multiple matches for a single row according to joins on and filter configuration.


# Use Case
We have a `REPORT` object. We use `ReportId` for the reference.
We want to load the `EVENT` object as the data sheet to be filled and saved by the user. 
We have different realtities regarding the data for this `EVENT` datasheet.

1. There are no entries for the `ReportId` in the `EVENT` datasheet.
In that case we get the information which `EVENT` entries are needed to be displayed and filled out by our master data within the `EVENT_TYPE` object.  `EVENT_TYPE` has a relation to `REPORT` via the Relation `EVENT_TYPE_RULE__EVENT_RULE__REPORT_TYPE__REPORT__ID`.
This information says: These kinds of events are needed for this type of report, so we need to display these entries in the `EVENT` datasheet for the user to fill out. There is also a second information source for the `EVENT` datasheet, which is the `REPORT_LOCATION` object. 
This object has a relation to `REPORT` via the Relation from the report object itself `REPORT_LOCATION__LOCATION`. This information says: The necessary events need to be displayed for each `LOCATION` relation of the report, meaning if i have two location relations i have the necessary events for each of them displayed in the `EVENT` datasheet. 
The user then fills out the `EVENT` datasheet and saves it.
2. There are already entries for the `ReportId` and their `LOCATION` in the `EVENT` datasheet.
Now we need to merge the existing data with the new data from the `EVENT_TYPE` and `REPORT_LOCATION` objects. The user should see the existing entries and any new entries that need to be filled out. The user can then update the existing entries or fill out the new ones and save the datasheet.
There are no duplicates in the `EVENT` datasheet, meaning if an entry already exists for a `LOCATION` relation and an `EVENT_TYPE` entry, it will not be displayed again as a new entry. The user can only then only update that entry or fill out the ones without an existing match.
3. All entires for the `ReportId` and their `LOCATION` in the `EVENT` datasheet are already filled out.
In that case we display all the entries and the user can edit them. No new entries are created and displayed. The user can only update the existing entries and save the datasheet.

**Additional feature (out of scope for the first iteration):**

`ReportId` is supplied by the configuration e.g. as a filter of the datasheet. This data needs to be used to fill the `ReportId` field of the `EVENT` datasheet. The user should not be able to change this value, it is only used to filter the data and fill the field.
We also have an additional client request to prefill `DATE_CATEGORY` an attribute of `EVENT` with a default value. This value is also supplied by the configuration e.g. by a filter in the datasheet and should be used to fill the `DATE_CATEGORY` field of the `EVENT` datasheet. The user should not be able to change this value, it is only used to prefill the field.

**Example Payload snippet:**
```JSON
{
  "object": "app.Planning.EVENT",
  "filters": [
    {
      "field": "ReportId",
      "operator": "==",
      "value": "100"
    },
    {
      "field": "DATE_CATEGORY",
      "operator": "==",
      "value": "PLAN"
    }
  ]
}
```
Expected Response when we already have some entries in the database but also entries that need to be filled out:
```JSON
{
  "rows": [
    {
      "REPORT": "100",
      "LOCATION": "200",
      "LOCATION__LABEL": "Demo location",
      "DATE_CATEGORY": "PLAN",
      "EVENT_TYPE": "301",
      "EVENT_TYPE__LABEL": "Project start",
      "MODIFIED_ON": "2025-01-15 09:00:00.000",
      "ID": "400",
      "NAME": "Demo project start",
      "START_DATE": "2025-02-01 00:00:00.0000000",
      "END_DATE": "2025-02-01 00:00:00.0000000",
      "DESCRIPTION": "Demo event",
      "MODIFIED_BY": "demo"
    },
    {
      "REPORT": "100",
      "LOCATION": "200",
      "LOCATION__LABEL": "Demo location",
      "DATE_CATEGORY": "PLAN",
      "EVENT_TYPE": "302",
      "EVENT_TYPE__LABEL": "Project end",
      "MODIFIED_ON": null,
      "ID": null,
      "NAME": null,
      "START_DATE": null,
      "END_DATE": null,
      "DESCRIPTION": null,
      "MODIFIED_BY": null
    },
    {
      "REPORT": "100",
      "LOCATION": "200",
      "LOCATION__LABEL": "Demo location",
      "DATE_CATEGORY": "PLAN",
      "EVENT_TYPE": "303",
      "EVENT_TYPE__LABEL": "Kickoff meeting",
      "MODIFIED_ON": null,
      "ID": null,
      "NAME": null,
      "START_DATE": null,
      "END_DATE": null,
      "DESCRIPTION": null,
      "MODIFIED_BY": null
    }
  ]
}
```

# Framework context
We already have classes and functions within our framework that support reading and mapping data. What we are missing is a way to define the data enrichment process in a structured way, so that we can easily configure and reuse it for different use cases. We need to define a way to specify the source objects, the relations between them, and the fields that need to be enriched.
We also need to be able to merge existing data with enriched data template structures. We already have a DataJoinMapping in it's early stage. 

**Features to keep in mind**:
- As far as the JOIN logic is concerned the DataSheet would be responsible for this, whilst the Mapper handles the transfer of columns and filters between DataSheets.
- We already have a `DataJoinMapping` class that can be used to define the relations between different objects and how to join them.


# UXON configuration
```JSON
{
	"alias": "exface.Core.ReadData",
	"object_alias": "app.Planning.EVENT",
	"joins": [
		{
			"join": "right",
			"join_on_columns": [
				{
					"left": "REPORT",
					"right": "REPORT"
				},
				{
					"left": "EVENT_TYPE",
					"right": "EVENT_TYPE"
				},
				{
					"left": "LOCATION",
					"right": "LOCATION"
				}
			],
			"join_on_filters": [
				{
					"left": "REPORT",
					"right": "EVENT_TYPE_RULE__EVENT_RULE__REPORT_TYPE__REPORT__ID"
				}
			],
			"join_data_sheet_mapper": {
				"from_object_alias": "app.Planning.EVENT_TYPE",
				"to_object_alias": "app.Planning.EVENT",
				"inherit_columns": false,
				"column_to_column_mappings": [
					{
						"from": "ID",
						"to": "EVENT_TYPE"
					}
				],
				"filter_to_column_mappings": [
					{
						"from": "EVENT_TYPE_RULE__EVENT_RULE__REPORT_TYPE__REPORT__ID",
						"to": "REPORT"
					}
				],
				"joins": [
					{
						"join": "inner",
						"join_on_columns": [
							{
								"left": "REPORT",
								"right": "REPORT"
							}
						],
						"join_on_filters": [
							{
								"left": "REPORT",
								"right": "REPORT"
							}
						],
						"join_data_sheet_mapper": {
							"from_object_alias": "app.Planning.REPORT_LOCATION",
							"to_object_alias": "app.Planning.EVENT",
							"inherit_columns": false,
							"column_to_column_mappings": [
								{
									"from": "REPORT",
									"to": "REPORT"
								},
								{
									"from": "LOCATION",
									"to": "LOCATION"
								}
							]
						}
					}
				]
			}
		}
	]
}
```
