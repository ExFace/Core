# Recommended app folder structure

The [component_registry](Component_registry.md) defines folders for prototypes of each model component. To stay 100% compatible, the following folder structure is recommended for all apps. 

## Folders for built-in component prototypes

- `vendor/myapp` - the root directory of the app
  - `Actions` - contains classes of actions (class name = action alias: e.g. "ReadData").
  - `Behaviors` - contains classes of object behaviors (class name = behavior alias: e.g. "TimeStampingBehavior").
  - `Config` - contains JSON configuration files. The default config file named "vendor.app.config.json" will be loaded automatically.
  - `Contexts` - contains classes of context types (class name = behavior alias: e.g. "FilterContext").
  - `DataConnectors` - Contains classes of data connectors (class name = connector alias: e.g. "MySqlConnector")
  - `DataTypes` - contains classes of context types (class name = context alias + suffix "DataType": "StringDataType" - the suffix is mandatory here because data types are often referenced from UXON and forcing the user think about adding "DataType" at the appropriate places just felt like a bad idea).
  - `Docs` - contains documentation files based on markdown syntax
  - `Events` - contains classes of events
  - `Formulas` - contains classes of formulas (class name = formula alias: e.g. "sum")
  - `QueryBuilders` - contains classes of query builers (class name = query builder alias: e.g. "MySqlBuilder")
  - `Facades` - contains classes of facades (class name = facade alias: e.g. "AdminLteTeplate"). Subfolders often contain facade dependencies.
  - `Translations` - contains JSON translation files. All files suffixed by the curren language code will be loaded into the translator automatically.

Note: The default app implementation uses the component type as suffix in the alias and class name (e.g. "MySqlConnector"), which has proven to be a good practice to make sure the component type is allways visible in the file header of the IDE.

## Adding new component types

Some apps like `axenox.GenAI` or `axenox.ETL` add new model components - AI agents and tools, DataFlow prototypes, etc. The original app chooses the folder for the new prototypes and registers it in the [component registry](Component_registry.md). Other apps should follow the same patter to avoid re-implementing factories.

- `axenox/GenAI/`
  - `AI`
    - `Agents`
    - `Tools`
- `axenox/ETL/`
  - `ETLPrototypes`

## Customizing the folder structure of an app

Each [app](app_as_container.md) is free to organize its files and folders as it sees fit. However, it will need to re-implement the container logic. This is not recommended. It will also probably not work with all prototypes - in particular not with those introduced outside of the core.