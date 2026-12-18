---
description: "Use when reading, editing, generating, exporting, or importing the ExFace metamodel. Covers direct model tools, SQL migrations, generated UIDs, and file-based fallback workflows."
name: "Working with the metamodel"
---

# Working with the metamodel

## Mental model

The metamodel has two representations. Before writing, identify which one
contains the latest changes and which one the task must update. Work in one
representation at a time; synchronize only when the other needs the result.

| Representation | Purpose | How it changes |
|---|---|---|
| Central model database | Combined runtime model of all installed apps | Model tools, administration UI, DataSheets, model builders, or app installation |
| `<app>/Model/` JSON files | Version-controlled and deployable model of one app | App model export or deliberate file edits as a fallback |

Export and import can overwrite changes in their destination:

- **Export** replaces the app's `Model` folder with data from the model DB.
- **Model import via install/repair** replaces the app's records in the model DB with data from
  the app's `Model` folder.

Do not export over unimported file edits or import over newer database changes.
If both sides contain changes, reconcile them before synchronizing.

## Preferred workflow: edit the model directly

**If the `WorkbenchMCP` server is available, use its tools for all metamodel
reads and writes.** They come from `axenox.GenAI.ModelReadWrite` and apply
the regular DataSheet logic: behaviors, validation, permissions and
concurrency checks. Do not write ad-hoc PHP scripts or raw SQL against the
model DB for changes these tools can perform.

- The tools may be deferred. Before concluding a tool is missing, search for
  it by its exact name (e.g. `WorkbenchMCP WriteModelData`). A search
  returning other tools does not mean the tool is unavailable - search again
  or call it directly once its schema is loaded.
- Having a read tool does not imply write access. Follow each tool's declared
  allowed operations, allowed objects and input schema.
- Use scripts or other workarounds only for operations the tools do not
  support (e.g. deletes, model generation, SQL migrations) - and say so
  explicitly when doing it.

1. Use `FindObject` or `GetComponent` to identify the component and confirm
   the metamodel object and attribute aliases. Use `ReadModelData` to read the
   exact records and values stored in the model DB.
2. Use `WriteModelData` to create or update only the intended records. For
   updates, retain the UID and original concurrency values from the read.
   Validate changed UXON with `ValidateUxon` when available.
3. Read back the changed records and verify that the final aliases and
   configuration resolve as expected.
4. If the change must be version-controlled or packaged, export the affected
   app once after all DB edits are complete. No import or repair is needed to
   apply changes already in the model DB.

If the tools are unavailable or cannot perform the required change, prefer
another supported direct workflow, such as the administration UI, CLI actions
(`vendor/bin/action`) or DataSheets. For read-only
work, fall back to the app's model JSON if dedicated read tools are unavailable.

For changes made by any direct workflow, export from
`Administration > Metamodel > Apps` or run from the installation root:

```sh
vendor/bin/action axenox.PackageManager:ExportAppModel <app_alias>
```

Review the export diff and remove only collateral confirmed to be unrelated.
Preserve concurrent user changes.

## Fallback: edit model JSON and import only if needed

Use file edits when a supported direct editing workflow is unavailable or
the task explicitly targets the exported files.

1. Make sure the files contain the latest relevant changes. Export first only
   if newer DB changes need to be captured and the export will not overwrite
   pending file edits. Review that export before editing.
2. Edit only the required records, parse the changed JSON files, and review
   the diff.
3. If the file edits must take effect in the current installation, import
   them with `InstallApp` (or `Administration > Metamodel > Apps > Repair`).
   Verify the imported records. Do not export again unless a later DB change
   needs to be captured in the files.

```sh
vendor/bin/action axenox.PackageManager:InstallApp <app_alias>
```

Deployment runs the metamodel installer automatically. Local app repair is
not needed for file-only changes or to run SQL migrations.

## Generate objects or attributes from a data source

Use `exface.Core:GenerateModelFromDataSource` after adding or changing tables
or columns. The action writes to the model DB, not directly to model JSON.

**The model generator owns UID creation for database-bound model entities.**
When it discovers a new table, column, relation, or other physical database
structure, it creates the corresponding model record and assigns its UID. Never
compute, derive, invent, or hard-code a new UID programmatically or directly in
model JSON for such an entity. This applies to objects, attributes, relations,
and other generated records. Preserve generator-assigned UIDs during
normalization and export. Only copy an existing UID when intentionally
referring to the model record that already owns it.

For a schema change, use this sequence:

1. Add migrations for every SQL engine supported by the app.
2. Run the required migration files explicitly with
   `axenox.PackageManager:InstallSqlMigrations`. This runs the selected SQL
   migrations without importing the model or repairing the app. Check the
   migration output before generating model records.
3. Run the model generator against the new table or existing object. It creates
   missing model records and their UIDs in the central model database.
4. Normalize inferred aliases, data types, relations, labels, and UXON directly
   in the model DB using the preferred workflow. Preserve every generated UID
   and physical `DATA_ADDRESS`.
5. Verify the normalized model, then export once if the records need to be
   bundled with the app. If normalization must be done in JSON instead, export
   the generated records first and follow the file-based fallback.

Run selected migrations from the installation root, listing file names in
execution order. Use file names with the `.sql` extension, not paths. See
[Running selected migrations](../../Docs/developer_docs/App_installers/SQL_Database_Installer.md#running-selected-migrations)
for installer selection and file matching rules.

```sh
vendor/bin/action axenox.PackageManager:InstallSqlMigrations <app_alias> UP "file1.sql,file2.sql"
```

For a new table:

```sh
vendor/bin/action exface.Core:GenerateModelFromDataSource --source=exface.Core.METAMODEL_SOURCE --app=<app_alias> --address=<table_name_or_mask>
```

For missing attributes of an existing object:

```sh
vendor/bin/action exface.Core:GenerateModelFromDataSource --object=<namespaced_object_alias>
```

Do not create a placeholder row with a made-up UID before running the generator;
an existing row can make the builder treat the physical structure as already
modeled and skip the record it should own. Normalize the generated model in the
model DB before exporting it whenever possible.

Model builders infer physical structure, not final domain semantics. Check all
of the following before considering a generated model complete:

- Rename generated object and attribute aliases to the app's established
  semantic format, commonly uppercase such as `AI_NOTE` and `AI_AGENT`.
- Keep physical table and column names in `DATA_ADDRESS`; changing an alias
  must not change its data address.
- Verify that the exported object directory matches the final namespaced alias,
  for example `Model/axenox.GenAI.AI_NOTE/`. If editing JSON directly, rename
  the object directory to match.
- Check relation attributes. Set `RELATED_OBJ` when foreign-key relations were
  not inferred, and compare flags with equivalent relations on neighboring
  objects.
- Choose the appropriate label attribute with `LABELFLAG`.
- Add `DEFAULT_EDITOR_UXON` when the object must open in generic edit dialogs.
- Compare with a neighboring object from the same app rather than inventing a
  new model style.

If generation fails after partially creating an object, fix the underlying
problem and rerun the same command. The builder should skip existing records
and create only missing ones. Verify the resulting counts and log instead of
assuming the first run rolled back.

## Model folder structure

Object-bound entities are grouped by namespaced object alias:

```text
Model/
  <app_alias>.<OBJECT_ALIAS>/
    02_OBJECT.json             Object properties and default editor UXON
    03_OBJECT_BEHAVIORS.json   Object behaviors, when present
    04_ATTRIBUTE.json          Object attributes and relations
    08_OBJECT_ACTION.json      Object actions, when present
    11_ATTRIBUTE_COMPOUND.json Compound attributes, when present
  00_APP.json                  App record
  01_DATATYPE.json             Non-object-bound model entities
  99_PAGE/                     Pages in page-specific JSON format
  Security/
    PageGroups/<group>/
    UserRoles/<role>/
```

Files such as `02_OBJECT.json` and `04_ATTRIBUTE.json` are exported DataSheet
UXON. Preserve their `object_alias`, `columns`, row UIDs, filters, and physical
data addresses. UIDs identify model records and are not values to calculate from
table names, column names, timestamps, or neighboring records. Change only the
relevant row properties.

Infrastructure apps can register custom model installers and store additional
subfolders, such as AI agent definitions. Those installers must be registered
by the owning app class; do not treat custom folders as ordinary metamodel
DataSheet exports.

## Validation checklist

- For DB edits or imports, read back the affected records, check the expected
  records and values, and resolve generated or renamed objects by their final
  namespaced alias.
- For generated SQL objects, verify that the metamodel covers the intended
  physical columns. When checking generation by rerunning
  `GenerateModelFromDataSource --object=...`, expect zero newly created
  attributes. This action writes missing records, so use it only when those
  writes are acceptable.
- For file edits or exports, parse changed JSON files and review the diff.
  Confirm that generated records retain their generator-assigned UIDs and
  physical data addresses.
- Exercise the affected UI or behavior when practical. Report relevant
  migration or installer warnings even if the command reports success.