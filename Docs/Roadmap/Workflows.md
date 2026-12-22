This file describes a new unified approach to managing Workflows and node graphs in general in the metamodel.

There are already many workflows implicitly defined in our models: `StateMachineBehavior`s, complex `ActionChain`s, data flows, and probably many more. They all work differently and have different configuration, but for many of them we use flow charts to make them better understandable for designers.  The idea is to add a standardized feature-rich node editor to allow working with all of the consistently.

To make this work we introduce a global NodeEditor widget and common interfaces, that different model components can implement to be editable via NodeEditor. Thus, the editor for StateMachineBehavior will have and edit workflow button, the editor for ETL flows, the editor for Autonomous agents, etc. The models of these components will still be saved where they are now, but using a common interface will allow the NodeEditor to open and edit them.

We will also add a generic workflow storage model, which will allow infrastructure app developers to add workflows to their apps in a plug-and-play manner in future. Without reinventing the wheel or having to copy one of the existing approaches.

## Use cases

These are use cases for the new node framework. We will not build them at once. We will pick most opportune depending on the situation, but we shall take them all into account when planning.

1. Workflow component - new set of core objects, that allow to design Workflows and other node graph types. Workflows shall be executable via `CallWorkflow` action.
2. Configurable AI agent flows. Currently we have a small Autonomous agent component, that is tied to a scheduled task calling a custom written action class. They have a mermaid graph saved as text to demonstrate the flow. All of this shall be replaced by a workflow based on the core workflow model and configurable via NodeEditor.
3. Node based editor for `StateMachineBehavior`. States and transitions will remain as they are, but there will be editable via NodeEditor to improve UX. This will be a state graph, not a workflow (nothing traveling along the edges)
4. Node based editor for `ActionChain`. Ideally wwith Nested chains in one graph!
5. Node editor for `CallActionBehavior`.  Especially useful when combined with one or more  `ActionChain`s in one NodeEditor.
6. Node editor for DataFlows. Nodes are steps, web APIs and file uploads.
7. Visualization of event flow through behaviors. Shows, when which behavior will be called after an event is fired. The event travels along the edges from behavior to behavior. Simulation would be cool here. Multi-event graphs would be especially helpful - e.g. Updating an object causes multiple events, that all trigger behaviors!
8. Action simulation. Similar to the event flow use case, but here we really simulate an action on a specific object and maybe even input data. Actions can save data, trigger behaviors, send messages - all of this is only visible when the action is really triggered - and only in the form of a tree in the action Logbook or a trace. The simulation will greatly simplify this.
9. Architecture diagram for API models. The exf_api tables are not quite finished. They were supposed to document all API endpoints an installation has and their connections to external systems. A graph would really help here! We could also visualize information flow for important object groups - e.g. a filter with a list groups (clients, orders, lroducts), which will easily show routes of each of them through the entire landscape.

## Workflow model

All the current implicitly included workflows will need to be made compatible with the global workflow model by implementing certain PHP interfaces and translating their current model components to the following graph entities.

To ensure maximum reusablitiy for different use cases, the base level shall not be bound to Workflows specifically, but shall be a generic node graph with edges and ports connecting edges to nodes. For visualization and comfortable editing we will create a node editor component.

### Node graphs

`NodeGraphInterface` and `AbstractNodeGraph` shall form the base of the framework.

All node graphs consist of
- nodes with ports
- edges connecting ports of nodes
- positioning information for the elements of they were aligned manually.

Node graphs are not automatically Workflows. Nothing flows through them by default. The visualize any type of node and connections between them.

Examples besides workflows:

- API maps can be visualized as node graphs
- EAM architecture diagrams showing applications and interfaces

### Workflow prototype

Workflow prototypes are UXON configurable node graph classes, that model Workflows.

In Workflows, edges are directed connectors. Work packages travel along the edges from node to node. Nodes receive these work packages trough in-ports, process them and pass on via out-ports.

Different workflow prototypes represent different types of workflows.

- runnable Workflows contain real logic and can execute it when "fed" with a work package
- simulatable Workflows can simulate the result for a given scenario.

### Nodes

Different node graphs have different types of nodes. While in a workflow each node is a step in the process, in a EAM diagram it is an application.

In Workflows nodes can be different too: they can represent an action, a DataFlow step, or a control-flow node like `SwitchNode` or `ForEachDataRowNode`

General properties all nodes have in common are:
- type
- name
- description
- Id - used for referencing, similar to widget Id. Some workflow prototypes generate fixed ids (e.g. state machine state ids are the states) while others allow users to change them (e.g. GenericWorkflow will generate an ID from the first name specified for the node, but will allow to change it later). Node ids must be unique intthe workflow.
- icon and icon set
- color

Depending on the node prototype, these properties can be stored in a data source (sql table), in UXON (e.g. in actions) or be hard-coded in the prototype.

#### Group nodes

Some nodes can enclose a group of of other nodes. E.g. `ForEach...` nodes contain on or more nodes, that will handle each work package being iterate over.

Group nodes have exactly one start node and one or more group end nodes (comparable to `break` statements in programming). Depending on the prototype these inner end nodes may lead to the same or different ports of the group node.

#### Loop nodes

#### Implications

Some nodes have implications - additional things worth showing on the canvas and even worth configuring separately, but hard-wired to their node.

Implications are similar to nodes, but they are not usable independently because you cannot just draw a connection from any node to any implication. Instead, the config of a node may produce a implication.

Implications must be visually different from nodes: they are shown as circles with an icon. A tooltip shows details for the implications. When the node is dragged, the implications move too. Dragging the implication itself allows to position it relative to the node. Deleting a node deletes all implications.

Examples:

- `CommunicationImplication` when a node produces notifications (e.g. `StateMachineStateNode`), each message is drawn as a separate implication with an  icon matching it's message prototype. The editor for the implications allows to configure the message (shows a dialog with `InputUxon`). The tooltip shows:
    - Message prototype class name
    - channel
    - comma separated list of recipients across all recipient types

Implications can be stand-alone and embedded depending whether their config is actually embedded in the node config. When an embedded implication editor is saved, the node needs to be rerendered, not just the implication.

Edges to implications are typically of a different type than edges between nodes.

### Edges

Edges are connections between nodes. Their properties are:
- name
- description
- line (soli, dashed, dotted)
- color

Edges can have prototypes too - e.g. in a `StateMachineGraph` they represent transitions.
### Ports

Ports are points on the border of a node, that edges can connect to. Port propeties are:

- name
- description
- alias (used in edge config)
- direction
- position: left, right, top, bottom

### Gates

Gates are port-pairs, that connect a group node to the outside. Gates are only possible for group nodes. They can be connected from the inside and from the outside.

Gates do not have own config or editors - they are part of the node, just like ports. However, they may have some logic:

- out-gates of loop nodes combine the results of individual loops

To symbolize this logic, gates can have icons. They are also displayed as bigger "bubbles" in the NodeEditor to underline, that they can have multiple edges.

### Work packages

Work packages (WPs) are the things, that travel along the workflow. Technically they will mostly be wrappers around so other object, which give Workflows standardized access to whatever they need.

Work packages are can be converted to and from UXON in order to save them in simulation scenarios.

Nodes will require certain types (interfaces) WPs. For example, the `ForEachDataRowNode` will require `DataWorkPackageInterface` with `getDataSheet()`. This interface can be implemented by a `TaskWorkPackage` (wrapper around `TaskInterface`) or `DataEventWorkPackage` (wraps data events).

Other types of node graphs may not need work packages (e.g. EAM architecture diagrams).

### Start and end nodes

It is important to show clearly, where start and end nodes of the workflow are and what they mean. Start nodes are triggers:

Start nodes define the information available at the beginning of the workflow

- `StartWithSchedulerNode` - if the workflow is triggered by a scheduled task, there may be no input data at all
- `StartWithActionNode` - when the workflow is triggered by `CallWorkflow` action we will have the input data at the beginning of it, we will also know the page and the trigger widget if the action was triggered by a button.
- `StartWithEventNode` - triggers a workflow via static event listener. Produces `DataEventWorkPackage` or simple `EventWorkPackage`.
- `StartWithBehaviorNode` - allows a workflow to be triggered from a behavior.

End nodes define, what the workflow can pass to the outside:

- `EndNode` - no output at all
- `EndWithDataNode` - the result is some data (needs to be passed into the node)

## Important entities

Important definitions:

- Node graph implementation = whatever  can supply a node graph prototype to work with the NodeEditor API. E.g. `StateMachineBehavior`, API models (objects over `exf_api` tables), all sorts of workflow implementations too.
- **Workflow implementation** = whatever represents a workflow - e.g. `ActionChain`, `DataFlow` and `EtlStepGroup` classes.
- **Workflowprototype** or more general **NodeGraphPrototype** = a bridge between the graph implementation and the NodeEditor API. It translates the generic editor API into whatever the implementation can work with. E.G. `StateMachineGraph` will allow to render a node graph from the `StateMachineBehavior` and to save changes back to the behavior.
- **Node and edge prototypes** = PHP classes, that implement node functionality. Some of the will be wrappers around other classes - e.g. the `StateMachineStateNode` will wrap a `StateMachineState` making it compatible with node graphs. There will also be stand-alone prototypes like `SwitchNode` and `ForEachDataRowRone`. Others will make existing model components usable as node - e.g. the `ActionNode`, which will allow to call an existing action or specify a new one (like a `Button` widget does)  inside a workflow
- **NodeEditor** - a widget for viewing/editing Workflows. Needs to know the workflow prototype and have a compatible MetaObject. In contrast to regular widgets it has ist own server api (middleware), that lets us build a tailored interaction model. It must be really easy to use!

## Implementation phases

The following implementation phases are meant to show more-or-less independent development packages. They need not be implemented in the exact order of numbering. Each phase results in separate usable features.

### P0. Generic NodeEditor

The very first step is to integrate the PoC into the core and allow drawing node diagrams and Workflows in particular.

Implement:

- NodeEditor
- Main interfaces
- SketchGraph and GenericWorkflow prototypes
- Nodes
    - `SketchNode` - fully configurable, but only for visualization.
    - `GroupNode` - just a container for any other nodes. Visual grouping only.
    - `SketchGroupNode` - fully configurable group placeholder (like `SketchNode`) for future group nodes.
    - SketchLoopNode
    - SketchStartNode
    - SketchEndNode
- Edges and ports
    - GenericEdge - simple edge to be instantiated by graph prototypes if they do not need special edge logic
    - SketchEdge - GenericEdge with fully configurable appearance
    - GenericPort - simple port to be instantiated by graph prototypes if they do not need special edge logic
    - SketchPort - GenericPort with fully configurable appearance
- Generic workflow SQL tables and metamodel.
- Node library and ability to create node templates

Exclude:

- Nested graphs (expandable nodes). Group nodes shall be possible, but not nested graphs of other types
- Clipboard operations
- Runnable workflows (`GenericWorkflow` will be editable, but not runnable until P1)
- Graph-wide revision-based concurrency detection (see [Concurrency detection](#concurrency-detection)). P0 uses regular `TimeStampingBehavior` checks with the documented gaps.

P0 is complete when a designer can:

1. Create nodes, ports, edges and visual groups.
2. Edit, move, clone, delete, undo and redo without intermediate database writes.
3. Save and reload an equivalent graph.
4. Preserve timestamps of untouched records.
5. Receive explicit validation, permission and concurrency errors detected by regular `TimeStampingBehavior` checks.
6. View the graph read-only without mutation.
7. Export/install an app-owned graph successfully.

#### P0 implementation status

Done (server side):

- Interfaces in `Interfaces/Workflows`: `NodeGraphInterface`, `WorkflowInterface`, `GraphNodeInterface`, `GraphEdgeInterface`, `GraphPortInterface`, `NodeTemplateGroupInterface`, `NodeGraphImplementationInterface`, `WorkflowImplementationInterface`.
- Base classes in `CommonLogic/Workflows`: `AbstractNodeGraph` (aliases, validation, templates), `AbstractGraphNode`, `AbstractGraphEdge`, `NodeTemplateGroup`.
- Prototypes: `SketchGraph`, `GenericWorkflow`, `Nodes/SketchNode`, `Nodes/GroupNode`, `Nodes/SketchGroupNode`, `Edges/GenericEdge`, `Ports/GenericPort`.
- `WorkflowSelector`, `WorkflowFactory`, exceptions in `Exceptions/Workflows`.
- SQL tables, metamodel (`exface.Core.WORKFLOW`, `WORKFLOW_NODE`, `WORKFLOW_EDGE` and prototype objects for the class pickers), page `Administration > Metamodel > Workflows`.
- Export/import via `MetaModelInstaller`.
- `NodeEditor` widget (PHP) and `NodeEditorApi` middleware registered in all facades based on `AbstractAjaxFacade`.

Done (UI):

- Facade-independent JS library `Facades/AbstractAjaxFacade/js/nodeEditor/exfNodeEditor.js` (+ `.css`) based on AntV X6 and Dagre: toolbar, node library with drag & drop, connecting ports, groups, details sidebar, undo/redo, auto layout, alignment, PNG/JSON export, minimap, maximize, read-only mode and a simple built-in JSON editor as fallback.
- `NodeEditorTrait` for facade elements and the jEasyUI element `EuiNodeEditor` (libraries configured via `LIBS.NODEEDITOR.*`).

Decisions taken for the UI:

- Editor dialogs are the regular buttons of the graph prototype (`getButtonToEditNode()`, etc.). The `NodeEditor` adds them as hidden child buttons and changes their actions: the dialogs are never refreshed from the data source (they show unsaved changes) and `ShowObjectEditDialog` saves via `SendToWidget` to the editor, while `ShowDialog` gets a single "Apply" button doing the same. The data getter of the editor provides the `attributes` of the edited element as input data, the data setter passes the dialog data to `node/render` or `edge/render`.
- The graph properties are edited in a separate dialog with only the properties of the workflow - not in its default editor, because the latter contains tables with nodes and edges, which would save directly.
- Nodes export a read-only `type_caption` for the editor (ignored on import like `is_group`).
- User templates are part of the graph configuration and are saved together with the graph.

Open: nested graphs, clipboard operations, a warning when closing a dialog with unsaved changes in the editor, integration in other facades (e.g. UI5).

Decisions taken during implementation:

- `attributes` vs. model properties of nodes and edges: when rendering a node or edge (`node/render`, `edge/render` - e.g. after an editor dialog was saved), the fields edited in the dialogs (`NAME`, `DESCRIPTION`, `ALIAS`, `PROTOTYPE_PATH`, `CONFIG_UXON`) win. When the whole graph is updated or saved, the model properties win - so direct changes in the editor (e.g. renaming a node inline) cannot be overwritten by stale `attributes`. Diagram data, group membership and edge connections are never taken from `attributes`. System attributes (`UID`, `MODIFIED_ON`) are passed through unchanged and are required to update existing records. After every server roundtrip, `attributes` are re-synced from the model.
- Graph-level `attributes` (name, alias, app, version, configuration) always win as there is no render route for the graph itself.
- The graph-level `CONFIG_UXON` stores the graph `diagram` together with the templates, but the `diagram` is excluded from the graph `attributes`.
- Nodes, edges and graphs are loaded and saved via DataSheets inside the `SketchGraph` - not via `ModelLoader::loadWorkflow()`.
- Saving compares every record with the storage and writes only real changes. Records deleted by someone else meanwhile produce an explicit concurrency error. Workflow alias + version must be unique per app - this is checked by the prototype because most databases allow duplicate NULLs in unique keys. Node aliases are unique case-insensitively.
- The `NodeEditor` only accepts graphs of its `graph_prototype` or prototypes extending it. If it has a fixed `graph`, it only loads and saves that graph. The API requires POST for `workflow/save` and `library/save`.
- `node/render` generates a unique alias for nodes without one - e.g. for nodes dropped from the library or cloned nodes.
- `library/save` adds a template to the graph model (without saving it). Templates of the `SketchGraph` are saved with the graph.
- `workflow/expand` returns an error until nested graphs are supported.
- `NodeGraphBehavior` and `exf_workflow_sim_scenario` are not part of P0.
- The installed Dagre package is `npm-asset/dagrejs--dagre` (`@dagrejs/dagre`, like the PoC).

### P1. Runnable generic workflows + `CallWorkflow` action.

Now that we can draw diagrams, we need to start running them. However, since we will not know exactly, what nodes real workflows will need, the most important objective of P1 is to establish a framework, that allows to add nodes and edges easily.

In P1 we focus on workflows saved in the generic workflow storage and triggered by `CallWorkflow` actions and by background processes (which is very similar as the scheduler triggers actions in the most cases).

Objectives:

- Create and save real workflows, that can be triggerd by a button or the scheduler
- Focus on extensible node and edges types
- Generic workflow nodes from P0 shall be used together with runnable ones. Many workflows after P1 will not be runnable end-to-end, they will contain generic nodes as placeholders. These generic nodes will also serve as objectives for the development of "real" nodes.

Implement

- NodeEditor
- RunnableWorkflowInterface
- Nodes, edges.
    - StartWithActionNode
    - StartWithSchedulerNode - very similar to StartWithActionNode, but triggered by the scheduler instead of a button.
    - CallActionNode
    - ForEachDataRowNode
    - SwitchNode
    - DataMapperNode - just applies a mapper to the input data and passes the resulting sheet further
    - EndWithResultNode - produces an ResultInterface
    - EndWithMesageNode - produces a message to be displayed to the user or logged
    - EndWithErrorNode - throws an exception
- Work packages
    - TaskWorkPackage, TaskResultWorkPackage

### P2. Runnable workflow for DevMan AI flows (codiware agent)

Time to build the first working Workflows. We will replace existing ProcessDevManTicket action with a configurable workflow and integrate it into the autonomous agent model in axenox.GenAI.

We will still use the Scheduler to start the workflow. Since schedules trigger actions, we will need the `CallWorkflow` action. The action will receive the same task as the ticket process action does now.

- `AiFlow` extends `GenericWorkflow`. Persistence in core workflow tables. Special prototype for workflows. Not sure, if it will have more methods, but it definitely needs a name.
- Nodes
    - StartWithSchedulerNode. This will be the default start node for `ScheduledTask` instances. It will passtthe task to the next action without really doing anything.
    - CallWebServiceNode to access DevMan API. Similar to CallWebService action, but without object binding. All placeholders filled from incoming work package. Will produce JsonPackage (or a `TaskPackage` with a `GenericTask`? )
    - ForEachJsonPathNode - iterates over the result of the given JSONpath (tickets in our case) and puts each in asseparate `JsonPackage` to pass on to the next node.
    - CallAiAgentWorkerNode - will call the agent with the same response schema as it does now. The result is a JsonPackage.
    - TryNode
    - EndNode
- Work packages
    - JsonPackage.
    - TaskPackage
    - TaskResultPackage
    - AiPackage


### P3. StateMachineGraph

To demonstrate other types of use cases (not typical Workflows) we shall implement the `StateMachineGraph` prototype and replace the current mermaid diagram with a dialog showing the NodeEditor.

Objectives

- Try integration with other model components using `StateMachineBehavior` as example
- use an existing UXON prototype (behavior) as storage for all graph elements
- prepare for future integrations: more behaviors, actions. etc.
- Test and fine-tune interfaces to fit different scenarios

Use the current mermaid diagram generated by `StateMachineBehavior` as example.

Implement

- NodeGraphImplementationInterface
- Prototype-specific graph selectors: the payload `class` (graph prototype) defines, how the `selector` is interpreted - e.g. `StateMachineBehaviorGraph` + behavior UID. No universal graph selector.
  - `NodeGraphInterface::getSelector()` and the graph constructors use `SelectorInterface` instead of `WorkflowSelectorInterface`
  - `WorkflowFactory::createNodeGraph()` knows, how to find the graph for each kind of prototype: `WorkflowSelector` and the core workflow storage for `AbstractCoreWorkflow`, `BehaviorSelector` and the behavior itself (`createFromBehavior()`) for `AbstractBehaviorGraph`. Prototypes do not create selectors or load themselves via static methods.
  - Empty graphs of abstract prototypes (e.g. for the editor buttons) are created by the factory too (`createEmptyNodeGraph()`, see `EMPTY_GRAPH_PROTOTYPES`)
  - `NodeEditor` passes selectors of prototypes not based on `AbstractCoreWorkflow` to the prototype as-is
- StateMachineBehaviorGraph - graph prototype, that renders the behavior as a graph and allows editing via NodeEditor
  - StateMachineStateNode.
  - ActionEdge
  - icon support for SketchEdge and GenericEdge
- Implications
  - GraphImplicationInterface - implemented
  - GenericImplication - similar to GenericEdge and GenericPort - implemented
  - CommunicationImplication - shows messages produced by a state machine state. The editor allows to configure the message (like a button does). The tooltip shows the message prototype, channel and recipients.
  - LockImplication - probably just a GenericImplication with a lock icon and a description
  - `implications` property for SketchNode to plan implications in future workflows (`SketchImplication`) - implemented incl. NodeEditor support (see [NodeEditor docs](../developer_docs/Facades/Common_JS_libraries/NodeEditor.md#implications))
- Button "Graph" in `Administration > Metamodel > Objects > Behaviors` and in `Object editor > Behaviors`. The old "Diagram" button in the behavior editor shall remain unchanged for now.
  - open Dialog with NodeEditor widget  for the selected behavior
  - hidden_if or only show the button if behavior class implements `NodeGraphImplementationInterface`
    - Give the button's action an input_invalid_if that is true when the behavior class doesn't implement NodeGraphImplementationInterface. The condition would be something like =IsA(<behavior class column>,'exface\Core\Interfaces\Workflows\NodeGraphImplementationInterface') == false.
    - Set hidden_if_input_invalid on the button so it hides instead of just being disabled.
    - The button then adds the formula column itself. The same check also runs on the server when the action is called.
  - formula `=IsA(col, interface)` returning bool after checking the file path or class in the first argument implements the given PHP interface (or extends the given php class)

The NodeEditor opened for a compatible behavior shall store its data in the behavior. Even the diagram UXON needed to save positioning information ist to be saved in the behavior UXON under `_diagram` (the underscore shall symbolize being a non editable property.

The editor shall not explicitly depend on StateMachineBehavior, but only on `NodeGraphImplementationInterface`, so that we can add other supporting behavior in future (e.g. `CallActionBehavior`). We can add a `NodeGraphBehaviorTrait` to share common logic between behaviors.

Editing actions of `ActionEdge`s uses the same mechanism as node editors: the default editor of `exface.Core.OBJECT_ACTION` is never refreshed from the data source and sends its data back to the NodeEditor via `SendToWidget`. Thus, nothing is written before the graph is saved.

- When loading, the graph reads the OBJECT_ACTION row of every transition action into the edge `attributes` (incl. `UID` and `MODIFIED_ON`).
- `edge/render` applies the dialog data. If the action alias changes, the transition in the state UXON changes too.
- `save()` writes the behavior UXON and all changed OBJECT_ACTION rows in a single transaction with regular `TimeStampingBehavior` checks.
- Edges need an `editable` flag respected by the editor: plain and named transitions as well as actions without an OBJECT_ACTION row (e.g. `exface.Core.UpdateData`) are not editable.
- If the same action is used by multiple transitions, changes from one edge must be applied to all of them before saving to avoid conflicting updates of the same record.

#### P3 implementation status

Implemented:

- `AbstractBehaviorGraph` - generic base for graphs stored in a behavior (`OBJECT_BEHAVIORS` row): selector = `BehaviorSelector` with the behavior UID, `WorkflowFactory::createFromBehavior()` asks the behavior for its graph via `NodeGraphImplementationInterface::getNodeGraph()`. Shared logic for behaviors is in `NodeGraphBehaviorTrait`.
  - The server is the single source of truth: every `update()` rebuilds the graph canonically from the resulting behavior config and the editor re-renders the whole graph after each change (editor option `render_graph_on_change`).
  - `_diagram` holds `graph`, `nodes` (by alias) and `edges` (by `from:port>to:port`). Saving writes only changed rows and keeps the order of properties in the stored config.
  - Graph properties dialog = the regular default editor of the behavior with the complete config incl. `states` (without `_diagram`). Changes of `states` there rebuild the graph - detected via a hash of the graph-owned config in the graph attributes.
  - Action edges: the default editor of `OBJECT_ACTION` (via `SendToWidget`), shared changes for edges of the same action, conflicting edits are rejected, renaming the action alias renames all transitions.
- `StateMachineBehaviorGraph` with `StateMachineStateNode`, `ActionEdge` and plain `GenericEdge`s for named/plain transitions (dashed, `editable: false` - set by code via `GenericEdge::setEditable()`).
  - Nodes: one in-port on the left, one out-port per transition named `to_<state id>` (port labels hidden), shapes start/end/rect. Plain self-transitions are not drawn. States without `transitions` (= all transitions allowed) have no edges.
  - Implications: `CommunicationImplication` per notification, one `LockImplication` for `disable_editing`, `disable_delete` and `disabled_attributes_aliases`.
  - Node editor: `InputUxon` with the `StateMachineState` UXON.
  - Adding/removing states and drawing/deleting edges is disabled via `editor_options`: states are added in the graph properties or behavior editor.
- Graph `editor_options` (`NodeEditorOptions`: `draw_edges`, `delete_edges`, `add_nodes`, `delete_nodes`, `render_graph_on_change`) and edge properties `editable`, `icon`, `icon_set` respected by the NodeEditor.
- Route `workflow/render` in `NodeEditorApi` to rebuild the graph from the editor model.
- Layout rules per graph prototype (`getLayoutRules()`, `GraphLayoutRules`): start states in the first and end states in the last column, ports sorted by the position of connected nodes, overlapping edges spread to parallel lanes and edge labels kept apart. Still based on Dagre - see [automatic layout](../developer_docs/Facades/Common_JS_libraries/NodeEditor.md#automatic-layout).
- Formula `=IsA()` (slashes accepted as namespace separators), object action `exface.Core.BehaviorGraphDialog` and "Graph" button in `Administration > Metamodel > Objects > Behaviors` and `Object editor > Behaviors`.

Open:

- Adding/removing states directly in the graph.
- Changing the app of an action in the action edge editor does not change the namespace of the transition.
- Transitions to unknown states are not drawn, but still produce an out-port.
- Edges can still cross. If Dagre is not good enough, ELK layered (`elkjs`) would offer port-aware layouts with integrated orthogonal routing - but it is large and licensed under EPL-2.0/GPL-3.0.

## Node editor

A unified `NodeEditor` widget is very important! Workflows are hard to understand, to develop and to test. The new NodeEditor shall make all of this more intuitive. App designers shall be able to edit Workflows in different components in a similar way, without bothering much about the specific implementation underneath.

The Designer widget shall allow to create, edit and even simulate a workflow easily - without having to jump between different dialogs. It shall save the workflow as a whole and not ervery part separately, like current editors often do. Simulation shall add confidence before saving.

### Visualization

The NodeEditor shall be built around an interactive flow chart. Basic features like adding nodes, connecting them, etc. shall be the same for all workflow types.

### Look&Feel

The NodeEditor shall be a JS library shipped with the Core, but easy to integrate with jEasyUI, UI5 and potential other facades. For the first step, only an integration in jEasyUI is required.

The UI shall be visually similar to the Markian Editor. However, the NodeEditor does not need to work stand-alone without the workbench.

Global layout:
- Top toolbar
    - buttons, that can be disabled and have an optional toggled state
    - button groups visually separated
    - overflow on narrow scrrens
    - dropdown buttons
- left sidebar for the node library. Title shows the Workflow prototype.
- right sidebar with the details for the selected node or edge: description, ports/ends, list of actions/buttons. But no editing here - only in popup dialogs.
- Edit-dialogs for nodes and edges. Maybe only nodes for some prototypes.

### WorkflowDesigner PoC

There is a PoC for the NodeEditor called "WorkflowDesigner" in `c:\EDF\wamp\www\WorkflowDemo\`. The PoC worked well. Use it as base. However, it was only there to prototype the look&feel. It did not have the correct JSON schema or storage models.

### Toolbar

The toolbar structure shall be the same as in the Markian editor. Allow workflow prototypes to configure the toolbar like users can configure the Markian toolbar.

- Undor/redo group
    - undo
    - redo
    - save
    - reset (reload the workflow discarding all changes)
- Editing group
    - Open workflow editor
    - Open node editor
    - Open edge editor
    - Clone node - this does not save the workflow yet! After cloning the editor is opened automatically, so the user can change the new node.
    - Delete node
    - Save node as template
- Layout group
    - Auto-layout
    - Reset manual connection points
    - Alignment tools from the PoC
- Context group - right aligned
    - Export dropdown
        - Download as PNG
    - Zoom control like in PoC
    - Fit to screen (auto-zoom)
    - Maximize - makes the editor go full screen (see same feaure in Markian editor)

#### Context menu

Some of the toolbar action are also available in a right-click menu for nodes and edges

- Open editor
- Clone (node only)
- Delete
- Reset manual connection points (edges only)

### Keyboard shortcuts

- ctrl+c, ctrl+x, ctrl+v for nodes
- ctrl+drag to copy a node

### Clipboard operations

TODO

### Sidebar

The sidebar shall show quick info for the selected node:

- id
- type
- name
- description

In simulation mode the sidebar shall show Simulation results as an overview + detailed results for selected node.

### Canvas elements
#### Nodes

Node visualization is standardized. The Workflow prototype supplies a set of node types, that define how the node looks like. If the user should be able to change some of these properties, this must be done in the model component, that gets converted to a node - e.g. to change the color of a state machine state, the user must open the node editor and change the `color` property of the corresponding state there.

#### Edges

Similarly, edges are generated from the model by the workflow prototype.

#### Ports

Ports are part of node definition. A node can have any number of input and output ports.

The number and properties of ports depend on the configuration of the model component behind the node. Thus, if a `SwitchNode` has three cases, we need three output ports. Some nodes (like the `NoOpNode`) can even allow direct configuration of ports in their UXON.

If there are multiple ports on one side, their names should be visible. I like how this looks in Dify. Note the node with approve and reject ports.

![Dify workflow](https://dify.ai/_astro/two-ways-workflow.DwiNhIH9_Z14Jkih.avif)



### Node and edge editors

Type specific editors can be opened for nodes and edges showing default editors or other action widgets for the objects behind the nodes of this specific workflow.

Editors will be widgets rendered by the UI facade. Their models ape provided by the graph prototype via `getButtonToEditNode()` (see "Buttons and permissions" below for details), so the NodeEditor cannot really know what exactly they are doing. It will need to send the data returned by the editor back to the server, so it can be processed ba the graph prototype, which will then return an updated model of the edited canvas element (node or edge).

For example, if the user opens the editor for a `SketchNode` and presses save there, the NodeEditor will receive the DataSheet produced by the editor as a JSON object in JS. It will place it into the `attributes` property if its internal model of the node and send that entire model to the servers `node/render` endpoint. This will not save the node the storage, but rather sync its model properties with its `attributes`. So if the user changed the `NAME` attribute and the `icon` inside the `CONFIG_UXON` attribute, the renderer will update the nodes `name` and `icon` property accordingly and return the new node model to the editor. This way the JS NodeEditor implementation does not need to know what exactly the editor widgets do - the graph prototype remains responsible for interpreting and applying the changes.

Rendering canvas elements by applying attributes must preserve unrelated draft changes—especially diagram positions and graph-local alias renames—and define which wins if overlapping values disagree during final save.

### Node library

Each workflow prototype shall supply a number of node types to show in the node library. Edges too if the prototype supports selectable types for its edges

We should have a `NodeTemplate` PHP class, that a prototype can configure to make nodes of this type appear in a common way. The template should set node properies in a way, that the node is recognizable even without any inner UXON config. Of course, when the config is there, the workflow prototype will generate node properties from that config.

Templates are organized in groups and shown in the left sidebar of the graph editor.

#### User templates

Some prototypes can provide a possibility for users to save their own templates. The prototype shall provide an editor widget for the templates and a storage for them. It should also define, in which groups users can place their templates.

### Nested graphs

An important feature of the node editor is the ability to show nested graphs at once.

For example, if we are working on some workflow with a `CallWorkflowNode` (or `CallActionNode` with `CallWorkflow` action), we can click expand on that node and see it's inner graph, which is another workflow. This allows to visualize processes across different model components!

Since it is all nodes and edges, we can even expand nodes housing different workflow types - the editor simply asks its server API to open a node and receives its editor widget. Similarly, it asks to expand a node and receives the inner graph - even if that graph is of a different prototype, it will still have nodes and edges!

Examples:
- `CallActionNode` with `ActionChain` in it. The chain is also a workflow implementation
- An autonomous AI agent, that fetches tickets from DevMan, categorizes them andddistributes them between other local autonomous agents. The orchestrator will have `CallAutonomousAgentNode`s, that a workflows themselves. Seeing them in the same editor would allow to visualize the information flow end-to-end: from reading the DevMan ticket through planning, implementing, testing - all the way to giving it back. All steps in this complex process taking part on one installation will become visible and even editable as a continuous graph!
### Disabled mode, viewer

Disabled NodeEditor will be used to visualize Workflows without editing. It should still be interactive though: show descriptions of nodes and edges, expand group nodes, open info dialogs, etc.

### Facade integration

We need to reuse the often complex editors for parts of the workflow (mainly nodes and edges). The editors shall still be rendered using the currently active facade. However, we cannot use ShowObjectEditDialog and similar actions as-is because the save data directly. Instead we can use their dialog widget and replace the saving buttons with a JS script, that will pass the data to the big workflow model in the NodeEditor instead of saving it.

To allow such a hybrid approach, we will use a NodeEditorMiddleware, that will provide the same server-side API across all facades. The middleware will translate AJAX requests required for a good editor widgets into PHP method calls for the workflow prototype classes, that will be supplied by the different workflow implementations.

### Buttons and permissions

Since we are going to reuse existing editors for nodes and edges, it is important, that these are rendered by the current UI facade in the same way as if they were regular buttons. All we need to do is to make sure they do not send their data to the UI facade directly, but leave it in the NodeEditor facade element.

The NodeEditor shall implement `IHaveToolbars` and `IHaveButtons` interfaces. It shall populate its toolbars automatically by getting buttons from the workflow prototype. This means, the editor will probably need to be rendered for a specific prototype. It is not quite clear though, how that will work with nested workflows. We expect most buttons to be ShowDialog actions, which are loaded lazily anyway, so chances are, that we could even press the "edit" button for nodes of other prototypes.

Graph prototypes will supply button widgets for every button in the editor, that require server interaction: e.g. `$workflow->getButtonToEditNode()`. There should be such a method for every button, the NodeEditor needs. Some of the button models may also be triggered by a single button in the NodeEditor UI - for example, the "edit" button will trigger the node editor or the edge editor depending on what is selected. The NodeEditor renders the JS code for all button actions provided by the prototype, but no necessarily all button widgets 1-to-1. We should actually see, what works better - having separate toolbar buttons to edit nodes and edges and show/hide them depending on the selection or having a single button that dynamically decides which editor to open.

The actions inside the editor dialogs will need to be modified for use in the NodeEditor. In most cases, we will replace the primary (save) button with a `CustomFacadeScript` action to pass data to the main editor model.

Since we will not explicitly perform the actions in the server, their policies will have limited effect. When building the buttons for the toolbar, the NodeEditor should check, if the user has access to the buttons action and only include the button in that case. This will at least allow non-data-dependent policies to work properly.

### Saving the graph

The editor keeps all changes in memory and passes them to the server at once - either as a separate request to the facade (handled by NodeEditorMiddleware) or as regular widget data returned by the data getter of the facade element rendering the widget.

Saving the data is handled by the node graph or workflow prototype. After all, saving an action chain is very different from saving a set of node and edges in the generic workflow model. So the task of the facade is basically to pass the modified JSON to the correct prototype instance:

- The NodeEditorMiddleware will use the `WorkflowFactory` to instantiate the workflow. If the request does not have a workflow selector, it will create an empty workflow from the prototype. Then it will call `$workflow->update($json)->save()`
- If the data is transported via regular action data (i.e. the `NodeEditor` widget is used alongside other widgets), the NodeGraphBehavior will take care of saving it. Technically it will use the same logic as the NodeEditorMiddleware, but it will pass the outer transaction to the prototype to ensure atomic save.

In any case, the entire workflow must be saved in a single transaction. If part of an outer action, it must be the outer transaction respectively.

The `save()` method must only save really changed nodes and edges. It is important for prototypes to track real changes!

Concurrency shall be handled by the prototype too. In P0, use the default concurrency detection of the underlying storage - e.g. TimeStampingBehavior. This means, prototypes must supply all system attributes to the editor via API and the editor must return them unchanged - e.g. in the `attributes` of the JSON model of the editor. Graph-wide protection is deferred; see [Concurrency detection](#concurrency-detection).

## Concurrency detection

### P0: regular timestamp checks

P0 uses regular `TimeStampingBehavior` checks when saving graph, node and edge records via DataSheets. The editor must retain the system attributes from loading and return them unchanged when saving. Rendering an edited node or edge must not replace the original concurrency values with freshly loaded ones.

These checks do not provide complete graph-wide protection. In particular, a stale complete graph can omit a concurrently added node or edge, or delete a record changed by another editor without supplying its original timestamp. Concurrent deletions and check/save races also need stronger coordination. These gaps are accepted for P0.

### Later: graph-wide revision for SketchGraph

Add a revision counter to the workflow record, initially `1`. This counter is separate from the workflow version: the version identifies a workflow definition, while the revision changes whenever its persisted graph changes.

Loading returns the revision in the graph's `attributes.REVISION`. The editor keeps this baseline unchanged throughout editing, including node and edge render requests.

When saving, the prototype starts or joins the save transaction and atomically claims the loaded revision before writing any graph changes. Conceptually, the storage operation is:

```sql
UPDATE exf_workflow
SET revision = revision + 1
WHERE oid = :graph_uid
  AND revision = :loaded_revision;
```

This SQL illustrates the required semantics, not an exception to the DataSheet-only data access rule. The implementation must provide an atomic conditional update with a reliable affected-row count through the data access layer.

- One affected row means the baseline still matches. The prototype can persist the validated differences.
- Zero affected rows means the graph changed or was deleted. Reject the entire save with an explicit concurrency error.

The revision claim and all graph changes belong to the same transaction. The database write lock must remain held until that transaction commits or rolls back. Competing saves based on the same revision cannot both succeed: after the first commits, the second no longer matches the original revision. Any failure rolls back the revision increment together with the graph changes.

Only actually changed records are written, preserving timestamps of untouched nodes and edges. A genuinely unchanged save must not advance the revision. On successful save, return the canonical graph with the new revision, assigned UIDs and refreshed system attributes. If an outer transaction owns the save, its rollback must also roll back these changes.

Every mutation path must participate, including direct node/edge writes, workflow metadata changes, deletion and installation/import. Runtime mutations should go through the graph prototype, or use equivalent revision coordination. A stale save must not recreate a deleted graph. The revision is not reliable if another write path can change graph data without coordinating it.

Keep individual timestamp checks where applicable. The graph revision additionally protects graph membership and deletion-by-omission. It deliberately rejects simultaneous edits to different nodes instead of automatically merging them. Comparing only the maximum `MODIFIED_ON` is not sufficient: deleting a non-maximum record or timestamp collisions can leave that value unchanged.

## NodeEditorMiddleware

This is the server side API for the NodeEditor - shared between all UI facades. It allows the `NodeEditor` widget to load its data lazily and save it explicitly instead of sending it via regular action request.

It is not quite clear, what saving mechanism is easier to implement and maintain: saving via API middleware or via NodeGraphBehavior. We can implement both and decide later which one to prefer based on practical experience.

### Payload JSON

The payload JSON has the same base structure for all prototypes. On top level it has the regular AJAX request properties used by many widgets: `widget`, `page`, `data` and possibly others. The `data` property contains the internal graph model used by the NodeEditor. That model corresponds to the UXON model of the graph prototype with a few extra properties like `class`. Using the UXON model as internal JS model simplifies the conversion between client- and server-side representations of the graphs.

Most nodes and many edges will have editor widgets - dialogs rendered by the facade and opened by the edit button ro double click. The `attributes` JSON object mirrors the contents of these editor dialogs. When the facade sends the request for editor buttons action, it will include the contents of `attributes` as a data row in the request, prefilling the editor. When the editor is saved, its data will be placed in `attributes` again. Consequently, values inside of `attributes` may overlap with other model properties sometimes: e.g. the `SketchNode` will have the `NAME` attribute in its editor widget as well as `icon` inside the `CONFIG_UXON` attribute, while both are regular properties of the node too.

`nodes`, `edges` and `ports` are complete lists. Items are UXON objects, that allow to completely restore the corresponding prototype class instance in PHP. These JSON objects can be simply applied to prototype classes from their `class` property via `importUxonObject()` except for the following properties:

- `class` - contains the prototype class to be instantiated
- `attributes` - contains data row returned by the editor dialog of the corresponding canvas element. This data is used to prefill the dialog when it is opened and render the changes introduced by the user via AJAX request to `node/render` middleware route.

If a node/edge exists in the storage, but is not included, it must be deleted. Newly created items will not have a UID.

```
{
    widget: <id_of_editor_widget>,
    page: <alias_of_page>,
    data: {
        class: \exface\Core\Workflows\GenericWorkflow, 
        selector: my.App.TestWokflow, // global graph selector - namespaced alias in the case of GenericWorkflow
        name:,
        description:,
        attributes: {
            UID:,
            MODIFIED_ON:, // and other system attributes
            APP,
            ALIAS,
            NAME,
            // Other attributes from exf_workflow table
        },
        nodes: [ // Each node is the UXON for its prototype class + attributes if the nodes corresponds to a metaobject row
            {
                class: \exface\Core\Workflows\Nodes\SketchNode, // PHP class or vendor-relative path
                group_parent_alias: null, // in-graph alias of the group node if this one is part of the group
                name:,
                description:,
                icon:,
                color:,
                attributes: { // this is the prefill/input data used for the editor dialog of the node
                    UID:,
                    MODIFIED_ON:,// and other system attributes
                    NAME:,
                    DESCRIPTION:,
                    ALIAS:,
                    PROTOTYPE_PATH: exface/core/Workflows/Nodes/SketchNode.php,
                    CONFIG_UXON: {
                        icon:,
                        color:,
                        ports: [
                            {
                                name:, // human-readable name of the port to show in tooltip when hovering
                                alias: <port_alias>, // unique within the node, used for identifying the port
                                descripiton:,
                                position: left|right|top|bottom,
                                direction: in|out
                            }
                        ]
                    }
                },
                ports: [ // Not all prototypes have configurable ports, so this is only needed sometimes
                    {
                        name:, // human-readable name of the port to show in tooltip when hovering
                        alias: <port_alias>, // unique within the node, used for identifying the port
                        descripiton:,
                        position: left|right|top|bottom,
                    }
                ],
                diagram: {
                    // size, position, etc. - things, that are only relevant for presentation in the diagram
                    // In the case of core workflow storage they will go into diagram_uxon, but other prototypes
                    // may save them elsewhere
                }
            }
        ], 
        edges: [
            // UXON to apply to the respective edge prototype
            {
                class: \exface\Core\Workflows\Edges\SketchEdge,
                name:,
                description:,
                from_node_alias: <in-graph_alias_of_a_node>,
                from_port_alias: <in-graph_alias_of_a_port>,
                to_node_alias: <in-graph_alias_of_a_node>,
                to_port_alias: <in-graph_alias_of_a_port>,
                attributes: {
                    UID:,
                    MODIFIED_ON:, // and other system attributes
                    // other attributes required for the edge editor
                },
                diagram: {
                    // position, cornders, etc.
                }
            }
        ],
        diagram: {
        
        }
    }
}
```

The exact contents of nodes and edges depends on their prototypes. The example above shows a SketchNode.

Newly created edges and nodes will not have UIDs or system attributes in their `attributes` object until they are saved. All references required for the NodeEditor to work must rely on in-graph aliases rather than UIDs. Aliases must be generated automatically if they are not provided by the user.

Referencing contract:
- Every node has a graph-local alias, including unsaved nodes.
- Payload edges reference node aliases and port aliases.
- Saving resolves these to database UIDs.
- Alias renames update parent and edge references.
- Save returns the canonical graph with assigned UIDs and refreshed system attributes.

### Routes

- api/nodegraph/
    - workflow/
        - load
        - save
        - expand - load a subgraph for a lazy group node (e.g. one with another graph type)
    - node/
        - render - applies changes from the node editor dialog to the node model (without saving the graph)
    - edge/
        - render - same as `node/render`, but for edges
    - library/
        - load
        - save

### Security

The middleware will not have its own authorization mechanism - it will only work if a non-anonymous session is active.

However, the middleware must check, if the current user has access to the page housing the editor widget and verify if the widget really exists there. Since we are not performing actions here, we cannot rely on the regular action authorization points, that takes care of these checks normally.

Currently, we do not plan to restrict access to certain workflows only. However, this could be made possible using DataAuthorizationPoint in the future. For now, a user having access to a workflow editor, that is not disabled, shall be able to save workflows.

## NodeGraphBehavior

Identifies its object as a node graph implementation. Can be used to save data provided by the `NodeEditor` widget inside regular action data. The behavior will intercept create/update requests, extract editor data from the data sheet and save it via node graph prototype.

Using the behavior is an alternative mechanism to saving via NodeEditorMiddleware. However, the NodeEditorMiddleware will still be required for its other routes like working with the libraries or rendering canvas elements.

## Running workflows

Some workflow prototypes are just there for editing and visualization (like for the StateMachineBehavior), others can explicitly be run. Since we want to keep the architecture as open as possible, there should be different types of runnable workflows expecting different input and producing different output.

The most obvious input/output contract is our standard TaskInterface (input) and TaskResultInterface (output) - this is what the `GenericWorkflow` will be. Its configuration is saved in the core generic workflow storage, the input is a task and the output is a task result.

These workflows can be triggered by the `CallWorkflow` action. They are similar to

## Reusing workflows

Workflows can be very complex and valuable. When a good workflow is created, it can be reused in different apps as long as it's input and output contracts are compatible with caller.

We could achieve that with a `CallWorkflowNode`, that has a workflow alias in its config. It would run the external workflow and pass its result to the next node. Maybe it is just a wrapper around `CallActionNode`? That could allow to use input and output mappers while still keeping the config fairly somple.

## Workflow classes and interfaces

- exface\Core
    - CommonLogic\
        - Workflows\
            - AbstractNodeGraph
        - Sectors\
            - WorkflowSelector
            - WorkflowNodeSelector
    - Interfaces\Workflows
        - NodeGraphInterface
        - NodeGraphImplementationInterface
        - WorkflowImplementationInterface
        - WorkflowInterface
        - GraphNodeInterface
        - StartNodeInterface
        - EndNodeInterface
        - GraphEdgeInterface
        - GraphPortInterface
        - SimulatableWorkflowInterface
        - RunnableWorkflowInterface
        - TaskHandlingNodeInterface
        - WorkflowSimScenarioInterface
        - WorkPackageInterface
        - DataPackageInterface
        - TaskPackageInterface
        - TaskResultPackageInterface
    - Workflows\  - prototypes go here. Prototype Autosuggest will list these files.
        - Nodes\
            - CallActionNode
            - SwitchNode
            - ...
        - GenericWorkflow
        - StateMachineBehaviorWorkflow
- axenox\GenAI
    - Workflows\
        - Nodes\
            - CallAgentNode
        - AutonomousWorkflow
- axenox\AtlassianConnector
    - Workflows\
        - Nodes\
            - ReadTicketsNode
            - UpdateTicketNode
            - CreateCommentNode

### Interfaces

#### NodeGraphImplementationInterface

All classes, that can be loaded into the NodeEditor API must implement this interface.

- `getNodeGraph() : NodeGraphInterface` - returns the configured workflow prototype

If needed, we could also add `WorkflowImplementationInterface`
#### NodeGraphInterface

This is the interface for all node graph prototypes.

- getName()
- getDescription()
- getVersion()
- getAliasWithNamespace()
- getAliasWithNamespaceAndVersion()
- getButtonToEditWorkflow()
- getButtonToEditNode()
- getButtonToEditEdge()
- update($uxon) - update the inner model (but not the storage) - probably, same as `importUxonObject()`
- save(?DataTransactionInterface $transaction = null) - save the current configuration. Passing the transaction will allow to place the operation in a larger transactional context.
- reload() - reload the current configuration from storage

#### WorkflowInterface

Extends `NodeGraphInterface`

#### RunnableWorkflowInterface

These workflows can run triggerd by a work package instance. The GenericWorkflow is one of them.

These workflow prototypes will need to know, which node to pass the task initially. They will go through all start nodes and ask each, if it is responsible for the given WP and trigger. Thus, a `StartWithActionNode` should know its action and will check, if the trigger is that particular action.

- run($workPackage, $trigger)
#### SimulatableWorkflowInterface

- `simulate($scenario)`
- `getSimulationScenarioPrototype()` - UXON schema class responsible for simulation input. This can be used to build an UXON editor widget for simulation input.

### Selectors

We will need selectors for
- generic task workflows (e.g. to select a workflow in `CallWorkflow` action) - UID or alias.
- workflow prototypes - alias, class name or file path. A MetaObject will be needed to make the selectable via InputComboTable
- node prototypes - alias, class name or file path. A MetaObject will be needed to make the selectable via InputComboTable

Many workflow prototypes based on existing components will use selectors of these components. For example, the `ActionChainWorkflow` will need the action selector, while the `DataFlowWorkflow` will need a data flow selector.

### Factories

A central `WorkflowFactory` shall be able to create instances of any type of workflow. It will provide `createXXX()` methods for the generic workflow storage too.

- `createNodeGraph(WorkbenchInterface $workbench, string $prototypeSelector, string $workflowSelector) : NodeGraphInterface` - generic factory method, that reads any workflow from the model. Since only prototypes know how their data is stored, the factory can only instantiate the prototype.
- `createWorkflow($workbench, string $workflowSelector) : WorkflowInterface` - creates an instance for a selector pointing to the generic workflow storage. The prototype is stored there, so we only need the alias or UID.
- `createWorkflowFromPrototype($workbench, string $prototypeSelector)` - creates an empty instance of the given prototype (required to create new workflows)

When a graph prototype is instantiated, it should take care of loading its data (nodes and edges) itself because the central factory does not know, where it is stored.

### Graph prototypes

#### SketchGraph

A freely definable node graph, not necessarily a workflow. Will be stored in the generic workflow storage to allow quick visualizations.

For example, if a client wishes to have a configurable flow of anything - we can put together a realistic visual configurator using the SketchGraph and demonstrate, how it would look.

This prototype does not have a built-in template library, but templates can be created from nodes in the editor directly. This will help design new workflow prototypes: not only an example workflow can be created, but also visual styles for required node types. These configurable templates are just nodes with full or partial configuration.

Custom templates shall be saved in the workflow UXON:

```
{
	templates_for_nodes: [
		{
			group_name:, 
			nodes: [
				{}
			]
		}
	], 
	templates_for_edges: []
}
```

#### GenericWorkflow

This prototype uses the core workflow storage, but produces runnable Workflows, that can be invoked by the `CallWorkflow` action.

In contrast to the SketchGraph, the GenericWorkflow is specifically designed to represent executable workflows. It relies on the core workflow storage and supports the invocation of workflows through start nodes like the `CallWorkflow` action.

#### StateMachineBehaviorGraph

Editable and improved version of the mermaid diagram generated by the `StateMachineBehavior`.

The prototype is a graph, not a workflow. It is neither runnable nor simulatable.

Workflow model:

- State = Node. The state id is the alias. Icon, color and description can be used ditectly. There are start and end states already - these are the corresponding start/end nodes.
    - States with notifications have a `CommunicationImplication`
    - States with `disable_delete` or `disable_editing ` must show a `LockImplication`
- Transitions = edges.
    - For named transitions, the edge shows the name.
    - Action transitions are represented by an `ActionEdge` with the action icon in the middle. The edge editor is the default editor for the action.
    - If there are no transitions, the node is displayed without edges - like in the mermaid graph.
- One in-port per node
- As many out-ports as transitions
- diagram data is saved directly in the behavior UXON in `_diagram` properties.

The graph can be generated from any StateMachineBehavior. It is important, that it gets a proper layout even if there is no diagram information.

Editors:

- Graph property editor = default editor for behaviors including the UXON editor, that allows to edit nodes, etc.
- Node editor = dialog filled by singe `InputUxon` widget, which is prefilled with a single StateMachineState UXON object. Ports and edges are generated when the node is saved. This is just a focused way to work with a single state.
- Edge editor = default editor for actions if the edge is an action. Non-action edges cannot be edited outside of the node editor. Edge cannot be drawn on the canvas (because we would not be able to distinguish between action edges and named edges).

Being able to open/edit actions directly from the behavior editor is a huge benefit!

#### CallActionBehaviorGraph

Starts with a number of events and shows, the called action including the chained actions (if it calls other actions like an `ActionChain`).

Ideally we should also show, what events and behaviors these actions would trigger, so the user sees all the resulting operations. Can we reuse the `EventFlowGraph` here?

#### EventFlowGraph



#### ActionChainWorkflow

#### DataFlowWorkflow

### Package prototypes

In Workflows work packages travel along the edges from node to node.

Workflow packages can be different, but they all must be conertable to UXON. This way, their contents can be used in placeholders like `[#~wp:$.task#]` independently of their type. Other placeholders may be type specific: e.g. nodes working with data can also offer `[#~data:#]` placeholders (or you could access task and result data separately via generic placeholder).

Nodes may be generic (support any WP incoming) or require specific WP type. In fact, this can even differ per port.

#### GenericWorkflowPackage

This is just a parameter bag similar to `GenericTask`. Parameters can be scalar values, arrays or objects. However, only scalars and arrays can be directly converted to UXON. Objects can only be converted if the implement `ICanBeConvertedToUxon` interface.

#### Data Packages

Interface for WPs with DataSheets

- `getDataSheet():?DataSheetInterface`
- `hasData():bool`

Common interface for many WP types: task packages, event packages, etc. Since many of them are wrappers for different types of objects (with and without data), this interface basically means, CAN transport data.

#### Task packages

Wraps `TaskInteface`. Publish task input data via `DataPackageInterface::getDataSheet()`.

#### Task result package

Wraps task results. Publishes result data in contrast to `TaskPackage`. Also implements `TaskPackageInterface`.

Generic `~wp` placeholders can access `~wp:$.task` and `~wp:$.result`

#### AI packages

Do we need special packages for `AiPrompt` and `AiResponse`? Taks/result packages are probably fine for now.

#### Event packages

Produced by `StartWithEvent` nodes. Implements `DataPackageInterface`.

#### HttpMessagePackage

Wraps an HTTP request and optionally the corresponding response. Allows placeholders to for response and request properties by converting both to JSON.

Attempts to covert bodies to JSON too. Obviously only if possible (e.g. for JSON and url encoded bodies) - otherwise only allows to access the body as a whole.

- `$.request.url.path`
- `$.request.url.params.myparam`
- `$.response.body.path.in.json`

#### Error packages

Contain an exception. An error port will issue a error package, which can be transformed by an error node into something else.

Can Exceptions have data? Probably, this can also implement `DataPackageInterface`.

#### Workflows without packages

Not all Workflows need packages. Non-runnable ones like `StateMachineBehaviorWorkflow` do not need packages.

### Port prototypes

#### Generic ports

#### Task ports

Support WPs with TaskInterface

#### Data ports

#### Error ports

Some nodes have special on-error ports, that produce `ErrorPackages` and allow to handle errors explicitly.


### Node prototypes

#### SketchNode

Completely configurable, like in the WorkflowDesigner PoC. UXON allows to describe ports, color, icon and even node type name freely. This will allow to visualize any future type of node.

When we model a new node graph using these nodes, it shall look like the real one in future. Consequently, when the new prototypes are implemented, they shall look like the configured generic nodes.

#### GroupNode

Group node. Can contain any other nodes. Everything configurable: name, icon, color. Visual grouping only - usable in regular workflows.

#### SketchGroupNode

Placeholder for future group nodes like `ForEachDataRow`. Like the `SketchNode` it is fully configurable - including the node type name, icon, color and ports (none by default) - but does not perform any logic and is meant for sketching workflows only. When a real group node is implemented, it shall look like the configured sketch group.

#### ActionNode

A node representing an action. This does not mean, the node will call the action. It is the base for all sorts of action-related nodes: `CallActionNode`, but also `StateMachineTransitionActionNode`.

The editor of a basic ActionNode will open the default action editor. This allows to quickly edit actions participating in any workflow.

There is one port on each side: for task and result packages.

If the action itself has `WorkflowImplementationInterface` (e.g. `ActionChain`), a link is shown to open that graph in a dialog (on-top of the current graph).

#### CallActionNode

Calls an action. Make it similar to `CallActionTool` in `axenox.GenAI`.

One port on each side. Returns TaskResult wrapped in a TaskResultPackage.


```
{
	action: {
		alias:
	}, 
	task: {
		class:, 
		data: [#~wp:$.data#]
	}
}
```

The `task` property is optional. If omitted, the work package will be passed if it implements TaskInterface. However, we can customize the task here.

#### CallWebServiceNode

#### ForEachJsonPathNode

Loop node, that can contain any number of any other nodes.

Accepts any package since all of them can be converted to UXON/JSON.

```
{
	json: [#~wp:$.response.body#], 
	foreach: $.items, 
	output: {
		class: // only if need another one than on in-side, 
		message: Processed [#~count#] items
	}	
}
```

Creates a `GenericWorkPackage` for every JSONpath match and passes it to the first inner node.

On the out side there are two gates: regular output and failure/error. The outgoing package is freely configurable.

If the out-gate needs to contain/combine data from the iterations. It is not quite clear, if there need to be different types of combination logic:

- Message with a count
- JSON array with data from each loop

#### ForEachDataRowNode

Another loop node - this time, we create new data packages for every row in the input data package.

The out-gates must provide a mechanism to combine the individual rows back into a single DataSheet.

#### IfThenElseNode

Forks the flow. Since it does not really do anything to the WP, it should look different from other nodes. Ideally more compact.

Mermaid state diagrams do as below. However, this adds another node-like element. On the other hand the rhombus is a wel known symbol. Maybe we can just use that and no regular node? The two out-edges can show the conditions.

```mermaid
stateDiagram
    state if_state <<choice>>
    [*] --> IsPositive
    IsPositive --> if_state
    if_state --> False: if n < 0
    if_state --> True : if n >= 0
```

#### SwitchNode

Like `IfThenElseNode`, but with any number of out-ports.

#### LogBookNode

Adds a line to an internal notebook for every input package. The line can contain placeholders filled from input.

The idea originated from logging inside loop nodes, but it is not quite clear if this justifies a separate node. After all, the Logbook is not really part of the business process.

Produces any type of package on the out side. The Logbook markdown can be used as text placeholder.

#### DataMergeNode

Multiple input data packages are merged into a single data sheet. Allows any package, allows to set a DataSheet on the out side (e.g task/result packages).

#### CallAiAgentNode

Call an agent and put it's response somewhere in the response.

One port on each side. Return an `AiRespone` wrapped in a `TaskPackage`.

```
{
	agent: my.App.TicketReviewer, 
	prompt: {
		data: [#~wp:data#]
	}, 
	response_output_path: $.data.rows[0].MY_ATTR
}
```

In future we could extend the config to be able to specify a response schema and use its properties as placeholders in the result.

#### CallAiAgentWorkerNode

Calls an agent and lets it do some work returning a state and a response text. The node has as many out-ports as there are states.

```
{
	agent: my.App.TicketReviewer, 
	prompt: {
		message: [#~wp:#]
	}
}
```

#### ErrorNode

Throws a defined exception. The class, message, code and hint are configurable.

#### TryNode

Try-catch around one or more nodes. Three out-ports: ok, catch, finally.

#### StateMachineStateNode

Special node for `StateMachineBehavior` states. Has rectangular shape to distinguish from process nodes with rounded corners.

### Edge prototypes

#### SimpleEdge

Just a line with optional arrow, color, weight and dashes.

#### GenericEdge

A regular connection without logic of its own. The code creating it sets its look (line, color, icon) and whether the editor can open it (`setEditable(false)` for edges, that merely visualize configuration of a node - e.g. the plain and named transitions of a state machine).

#### ActionEdge

An edge, that represents an action triggered by a button. The edge shows the circle with the icon of the action in the middle. The edge editor is the default editor for the action.

## Generic workflow storage

The core shall provide the storage for GenericWorkflow configs. This means, designers can create Workflows, that takes `TaskInterface` as input directly in the core. These Workflows can be triggered by `CallWorkflow` Action and run synchronously - similarly to `ActionChain`. These generic Workflows should make it easy to design Workflows for any app.

The GenericWorkflow prototype supports any `TaskHandlingNodeInterface` nodes. So it's node library will search all node prototypes

One of the first use cases for generic Workflows will be Autonomous AI flows. Technically they are just generic Workflows with `CallAgentNode`s inside, that can be triggered by scheduler or via AI chat. They will have a separate `AutonomousAiWorkflow` prototype, that extends from `GenericWorkflow`. It is not clear yet, if this prototype will have any own implementation, but we need a separate prototype for filtering.

### Tables

Required columns are marked with `*`.

- exf_workflow
    - *name, description
    - *alias - чтобы можно было указать в [[CallWorkflow]] - use AliasGeneratingBehavior.
    - app_oid - nullable - workflow можно экспортировать как часть модели серез [[MetamodelInstaller]].
    - *version - no null, default "1.0"
    - *prototype_path
    - config_uxon
- exf_workflow_node - each node is a row here. Which nodes are possible depends on the prototype.
    - *workflow_oid
    - *name, description
    - *alias (node alias is the in-workflow id, not the UID)
    - parent_alias - nullable - indicates the parent node in case it belongs to a group node. Whether a node can be a group node (or be expanded) depends on the prototype and is not saved here explicitly.
    - *prototype_path
    - config_uxon
    - diagram_uxon - JSON with diagram coordinates. Keep that separately from config_uxon as we don't want to show this to the user editing the node.
- exf_workflow_edge
    - *workflow_oid - added to simplify loading, exporting and deleting edges together with their workflow
    - name, description
    - *from_node_oid - UID of the from-node in the DB
    - *from_port_alias
    - *to_node_oid - UID of the to-node in the DB
    - *to_port_alias
    - *prototype_path
    - config_uxon
    - diagram_uxon - coordinates of corners, etc.
- exf_workflow_sim_scenario
    - *name, description
    - input_uxon

### User interface

A new page shall be created in `Administration > Metamodel > Workflows`. It will list all workflows

Columns

- name
- app alias, workflow alias, version
- prototype path
- number of nodes
- description - `Left(60)`
- modified_on, modified_by

Buttons:

- New (regular default editor)
- Edit (opens a dialog with only the NodeEditor saving via middleware), bound to double click
- Open (default editor)
- Copy
- Delete

### Selector and factory

Alias selector with optional name space and version - similar to `AiAgentSelector`.

The `WorkflowFactory` will take care of instantiating graphs and workflows stored in the generic model with support for version-less selectors - very similar to `AiFactory` agent instantiation.

To load node and edge data, these workflows will call `ModelLoader::loadWorkflow()` (for graphs too - the name is easier to understand than loadNodeGraph).

### Editors for nodes and edges

We will define regular default editors for node and edge objects and reuse them in the NodeEditor widgets as editors. This ensures maximum consistency.

Since editor data is buffered in the internal JS model of the editor and sent to the server only upon explicit save, we will need to pass editor data in the `attributes` of the JSON models and use this in the prototype when saving.

### Saving changes

Track changes inside the prototype, translate changed nodes and edges into DataSheet rows and save them via DataSheet API. This will automatically check permissions, apply default values, etc.

The editor will supply system columns via `attributes` of graph, nodes and edges for regular `TimeStampingBehavior` checks in P0. The remaining graph-wide concurrency gaps are accepted for this phase. Revision-based protection by the graph prototype is deferred; see [Concurrency detection](#concurrency-detection).

One instance of the prototype will represent one specific workflow version. New versions can only be created from scratch or by copying an existing one.

### Installer

Extend the `MetaModelInstaller` to export generic workflow data in the following structure:

- Model/Workflows/
    - my.App.MyWorkflow/2.0/
        - 31_WORKFLOW.json
        - 32_WORKFLOW_NODE.json
        - 33_WORKFLOW_EDGE.json

The `DataInstaller` installs model files in the order of their file names across all folders. The prefixes `31`-`33` make sure, workflows are installed after objects, attributes and all other core model entities.

## Workflow sketches

There are special nodes, ports and edges, that are used to "draw" graphs and Workflows freely and to visualize potential future funktionality. These do not have any logic. Instead, their UXON prototypes allow to change their appearance completely - even the prototype name shown in the NodeEditor.

Designers can use sketches to plan future canvas elements and their config. Sketch prototypess allow to define arbitrary UXON properties, so that a designer can build a workflow exactly like he needs and let it be implemented later.

## Simulation

One of the big problems of current multi-editor workflow models is trying out the config. We currently need to edit the nodes, save them (close the editors), visit a UI page, navigate to the place where the workflow can be started, start it for some demo data, see logs or traces to dig in. This is slow and often frustrating - especially if test data needs to be recreated.

The new NodeEditor will simplify this! It will allow to define example input data (reusable!) for different scenarios and run the workflow right from the editor. The flow chart should show the path this particular runnhas taken. Such simulation scenarios shall be saved for reuse.

Simulation shall be done on server-side by the workflow prototype. Not all prototypes will support it.

### Simulation scenarios

In addition to the input data, sim scenarios will probably need some extra configuration. For example, the prototype could add listeners to data writes of certain objects and prevent them. This would allow to reuse the same data over and over again!

This means, simulation scenarios are also UXON prototypes. Different workflow prototypes may require different specario prototypes. The scenario models defined in the NodeEditor fill a scenario prototype with configuration.

### Simulatable nodes

Simulation will need to make sure, that no changes are made anywhere. It is not quite clear yet, if nodes need a separate `simulate()` method (and SimulatableWorkflowNodeInterface) or if some event listeners registered by the workflow and mocking changes are enough. Ideally, as many Workflows should be simulatable as possible.

### Simulated WPs

Some nodes may need result WPs/data provided explicitly in the scenario definition. In this case, the nodes can be referenced by their ID. 