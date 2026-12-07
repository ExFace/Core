# Component registry

The component registry in `<installation_root>/config/ComponentRegistry.config.json` describes model component types that can be discovered and handled consistently across apps. Core owns this registry and does not depend on consumers such as GenAI. It is maintained automatically when apps are installed. Each app must register its UXON prototypes and configurable administration components here to make the properly discoverable.

## Structure overview

Each app fragment is keyed by component type. The combined installed-level registry stores these
definitions below `COMPONENTS`, with app ownership tracked in `SOURCES`. 

## Registry properties

Common component properties include:

| Property | Purpose | Example |
| -------- | ------- | ------- |
| `name` | Human-readable component name. | `Action` |
| `description` | Description of the component type and its responsibilities. | `Objects in the metamodel` |
| `uxon_properties` | List of UXON property names that reference this component type. | `[action_alias]` |
| `selector` | Selector class and factory used to instantiate components. | |
| &nbsp;&nbsp;&nbsp;&nbsp;`class` | Fully qualified selector class name. | `\exface\Core\CommonLogic\Selectors\ActionSelector` |
| &nbsp;&nbsp;&nbsp;&nbsp;`factory` | Factory method to construct the component from the selector only - in `\namespace\Class::method` notation. | `\exface\Core\Factories\ActionFactory::create` |
| `prototypes` | Configuration of PHP-backed component prototypes. | |
| &nbsp;&nbsp;&nbsp;&nbsp;`app_subfolder` | App subfolder containing prototype classes, for example `Actions`. | `Actions` |
| &nbsp;&nbsp;&nbsp;&nbsp;`class_suffix` | Suffix for prototype class names, for example `Action`. | `Action` |
| `documentation` | Component documentation configuration. | |
| &nbsp;&nbsp;&nbsp;&nbsp;`app_docs` | App documentation reference; currently `null` in Core's registry. | `null` |
| &nbsp;&nbsp;&nbsp;&nbsp;`ai_instructions` | AI instruction reference; currently `null` in Core's registry. | `null` |
| &nbsp;&nbsp;&nbsp;&nbsp;`markdown_printer_class` | Fully qualified class name of a specialized Markdown printer to be used to print markdown docs for instance of the component. The class must implement the `MarkdownInstancePrinterInterface`. | `\exface\...\ActionMarkdownPrinter` |
| `search_selector_data` | [DataSheet](../UXON/UXON_prototypes.md?selector=%5Cexface%5CCore%5CCommonLogic%5CDataSheets%5CDataSheet) or list of DataSheets for finding saved component instances. | See template examples below |
| `search_prototype_data` | [DataSheet](../UXON/UXON_prototypes.md?selector=%5Cexface%5CCore%5CCommonLogic%5CDataSheets%5CDataSheet) for finding PHP-backed component prototypes . | See template examples below |
| `model` | Description of where to read and write the component's model. | See [model descriptions](#model-descriptions). |
| &nbsp;&nbsp;&nbsp;&nbsp;`objects` | Map of fully qualified object aliases to descriptions of their role. | `{"exface.Core.OBJECT": "Object definitions"}` |

## Component selector enumeration

`ModelComponentDataType` uses installed registry keys as allowed values and
component names as labels. Schema generation and runtime parsing use the same
value-label map, so registered app components such as `ai_tool` are valid
selectors even when their labels differ from their keys. The inherited `values`
configuration can replace this map to restrict a selector to a subset of
components.

## Model descriptions

Use `model.objects` to guide humans and agents to the objects that store a
component's configuration. Include the main object, supporting configuration
objects, assignment objects, and relevant read-only prototype catalogues.
Descriptions should explain which object to read or write, and where embedded
configuration lives.

```json
{
  "object": {
    "name": "Meta object",
    "model": {
      "objects": {
        "exface.Core.OBJECT": "Object definitions",
        "exface.Core.ATTRIBUTE": "Attributes belonging to an object",
        "exface.Core.ATTRIBUTE_COMPOUND": "Components of compound attributes"
      }
    }
  }
}
```

`ComponentRegistryInterface::getComponentObjects($component)` returns this
alias-to-description map. Enumerate `getComponentKeys('model')` to collect the
objects across all registered component types. An object may appear under more
than one component; consumers should deduplicate aliases.

This is a navigation description, not a DataSheet template or a field allowlist.
Read the metamodel to discover the current attributes, relations, required
values, defaults and write restrictions. Listing a read-only object does not
make it writable or bypass authorization. A component without `model.objects`
does not contribute any model objects.

GenAI's `ModelComponentReadWriteTool` uses these objects automatically for its
configured `read`, `create` and `update` operations, retaining the original
concurrency values on reviewed updates. `ModelComponentImportTool` derives
import fields from direct writable attributes and the UID of writable registered
objects. Imports use normal DataSheet upsert behavior and load current lock
timestamps for compatibility with configuration imports. Neither tool grants
access beyond normal DataSheet permissions.

## Search data templates

`search_selector_data` and `search_prototype_data` remain DataSheet UXON queries
for discovery. They are independent of `model.objects`: a search can use a view,
while edits belong in an underlying configuration object. Use `[#~query#]` in
conditions for the search term.

## How to add a new component type

Each component must have a system-wide unique key. Use something specific to your app to avoid conflicts: e.g. all data flow related components in the `axenox.GenAI` app start with `dataflow_`. 

The top-level properties `name` and `description` help other people understand the purpose of the component. Give your
component a precise description explaining its responsibilities.

### Components with selectors

Components, that need to be referenced (typically in UXON) must have [selectors](Using_metamodel_components_in_the_code_via_selectors.md): aliases, UIDs, etc. If your component needs an alias, create selector classes and write a factory method to instantiate the component from the selector only. If the component does not need a selector, omit the `selector` property. 

```json
{
  "selector": {
    "class": "my.App\\Common\\Selectors\\MyComponentSelector",
    "factory": "myApp\\Factories\\MyComponentSelectorFactory::createFromSelector"
  }
}
```

## App fragments and the registry installer

Each app can include its own `Config/ComponentRegistry.config.json`. When an app is installed, the [`ComponentRegistryInstaller`](../../CommonLogic/AppInstallers/ComponentRegistryInstaller.php) will copy the content of the app registry file to the global registry. This installer does not need to be registered separately - it is included by default (like the `MetaModelInstaller`). It will keep the global registry up-to-date every time apps are installed. Consequently, if you change something in the component registry of an app, you must install/repair the app to make your changes effective. Avoid editing the global config manually because your change will be overwritten the next time the corresponding app is installed.

An app fragment is a JSON object keyed by unique, lowercase component keys:

```json
{
  "agent": {
    "name": "AI agent",
    "description": "Configured agents",
    "uxon_properties": ["agent_alias"]
  }
}
```

Use the fields appropriate to the component; not every type supports every
operation. The example above declares metadata only, not a working agent selector
or model-object description.

On installation or repair, the installer combines app fragments into:

```text
<installation_folder>/config/ComponentRegistry.config.json
```

The generated file contains the combined definitions and their ownership:

```json
{
  "COMPONENTS": {
    "object": {"name": "Meta object"},
    "agent": {"name": "AI agent"}
  },
  "SOURCES": {
    "exface.Core": ["object"],
    "axenox.GenAI": ["agent"]
  }
}
```

- Installing an app replaces its complete previous contribution. Renamed or
  deleted keys are removed, and repeated installation does not duplicate entries.
- If an app removes its fragment, its next installation removes the old entries.
- Uninstalling an app removes only its own entries.
- A component key can belong to only one app. Collisions fail installation
  rather than silently overriding another app's metadata.
- Definitions are copied as complete objects, not recursively merged. Ordered
  lists, including DataSheet columns, retain their order.
- When creating the global file for the first time, the installer includes Core's
  fragment even if a different app is being installed first.

Writers hold a lock on `ComponentRegistry.config.json.lock` throughout the
read-modify-write operation and use the file manager's atomic file replacement.
The lock file intentionally remains in place. Invalid JSON, invalid component
containers, inconsistent ownership and write failures are reported as errors;
failed validation does not replace the existing registry.