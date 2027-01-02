# Workflows and node graphs

## Quick links

- [NodeEditor widget](../Facades/Common_JS_libraries/NodeEditor.md)
- [Graph sketches](Graph_sketches.md)

## Naming of prototypes

- `Sketch...` prototypes (`SketchNode`, `SketchEdge`, `SketchPort`, `SketchGate`, `SketchGroupNode`, `SketchLoopNode`, ...) are meant for prototyping. They are fully configurable via UXON and the nodes and edges accept any other UXON property to draft the model of future prototypes. Only the `SketchNode` has the `type_name` property to "fake" node types, that do not exist yet.
- `Generic...` classes are general purpose. `GenericWorkflow` uses the workflow storage of the core and produces real workflows. The `SketchGraph` uses the same storage (implemented in the abstract `AbstractCoreWorkflow`) and is the graph prototype for sketching: only its UXON annotations suggest sketch nodes and edges, while the abstract base classes stay neutral. The `GenericEdge` is a regular edge without logic of its own: it accepts only supported UXON properties and its `line` and `color` are set by code. The `SketchEdge` extends it and makes them UXON properties.
- The node library of a workflow offers the sketch prototypes in the group "Prototyping".

## Start and end nodes

Nodes implementing `StartNodeInterface` start a workflow, those implementing `EndNodeInterface` end it. The graph validation rejects edges leading into a start node or out of an end node. The NodeEditor draws start nodes pointed to the right and end nodes pointed to the left.

`SketchStartNode` and `SketchEndNode` are placeholders for them: they get the pointed shape and a single default port (`out` or `in`) automatically.

## Ports and gates

Edges connect nodes via *ports* and *gates*. Both are referenced by their alias in the edge (`from_port_alias`, `to_port_alias`) and both have a `direction` (`in` or `out`) and a `position` (side of the node). The difference is, where they can be connected from:

| | Port | Gate |
| - | ---- | ---- |
| Used by | simple nodes (`ports`) | groups and loops (`gates`) |
| Prototype | `SketchPort` (`GraphPortInterface`) | `SketchGate` (`GraphGateInterface`) |
| Looks like | small dot | big bubble with an icon |
| Connectable from | outside only | outside and inside |
| Icon | no | `icon` of the gate or a default of the group |

A gate is used from both sides of the border of its group:

- An **in-gate** receives edges from the outside and starts edges to the nodes inside the group.
- An **out-gate** collects edges from the nodes inside the group and starts edges to the outside.

Consequences for app designers:

- Simple nodes have ports only. Groups have gates only - `ports` are rejected for groups.
- A group without gates is just a frame: edges cross its border and connect directly to the nodes inside it.
- A group with gates is a boundary with explicit inputs and outputs. Edges from inside may only connect its gates with nodes of this group (including nested ones). The graph validation and the editor reject other edges.

## Loops

The `SketchLoopNode` (a placeholder for a loop over data rows) is a group with gates. Its gates (`SketchLoopGate`) also define, what happens with the results of the iterations - everything is configured in `gates`:

- Every in-gate is a *start* (play icon). Connect the previous step to it from the outside and draw edges from it to the first nodes inside the loop - they are started for every iteration.
- Every out-gate is a *collector*. It aggregates the results of all iterations: draw edges from the last nodes inside the loop to it and continue the workflow from it on the outside. Its `collector` is `last_value` by default; other collectors are `count`, `collect_rows` and `combine_json`. `value_if_empty` changes the result for zero iterations. The icon depends on the collector.
- An out-gate with `collector` = `failures` is a *failure* gate (warning icon). It collects failed iterations: errors inside the loop lead there automatically, edges from nodes inside mark an iteration as failed explicitly.
- Loops can be nested: the gates of an inner loop stay inside it.

```json
"gates": [
    {"alias": "in", "direction": "in", "position": "left"},
    {"alias": "count", "name": "Count", "direction": "out", "position": "right", "collector": "count"},
    {"alias": "failed", "name": "Failed", "direction": "out", "position": "bottom", "collector": "failures"}
]
```

Set `icon` in a gate to replace its default icon. Icons can be names of the facade icon set or SVG markup.

## Implementing groups with gates

- Return `GraphGateInterface` instances from `getPorts()` of the group. `AbstractGraphNode::getGates()` filters them.
- Override `AbstractGraphNode::getGateIcon()` to give gates default icons depending on their purpose. These icons are exported read-only as `gate_icons`, so they are not stored with the configuration.
- Override `getGroupKind()` if the editor should draw the group in a special way (e.g. `loop`).

The NodeEditor reads `gates` and `gate_icons` from the exported node data, draws all gates as bubbles and reserves a lane for them inside the group. The bubble size is set by `GATE_RADIUS` in `exfNodeEditor.js`.

## Implications

Implications (`GraphImplicationInterface`) are things a node causes besides the regular flow - e.g. notifications being sent or data being locked. They are not nodes: they cannot be connected by edges and always belong to their node. The NodeEditor draws them as small circles with an icon, that move and are deleted together with their node.

- `GraphNodeInterface::getImplications()` returns them. `AbstractGraphNode` exports them for the editor as `implications` in the node data and has none by default.
- Implications are only *configurable* if the node prototype has a `setImplications()` method - like the `SketchNode`, which accepts `SketchImplication`s to plan implications of future prototypes. Other prototypes produce `GenericImplication`s from their own configuration (e.g. a state machine state with notifications) and ignore the `implications` sent back by the editor.
- Each implication has an `alias`, that is unique within its node. Sketch implications without alias get one generated from their name.
- Their position relative to the node is presentation data of the node: `diagram.implications.<alias>` = `{"x": ..., "y": ...}` (center of the circle relative to the top left corner of the node). Implications without position are placed in a row on the top border of the node.

## Graphs of behaviors and other model components

Model components can be shown as graphs if they implement `NodeGraphImplementationInterface`. The graph prototype decides, how its `selector` is interpreted: e.g. `StateMachineBehaviorGraph` expects the UID of the behavior (`BehaviorSelector`), while core workflows use a `WorkflowSelector`.

`AbstractBehaviorGraph` is the base for graphs stored inside the configuration of a behavior:

- The graph is rebuilt from the behavior configuration on every `update()`: the editor sends its model, the graph takes the configuration from the nodes and edges and builds nodes and edges again from the result. The NodeEditor re-renders the whole graph after each change because of the editor option `render_graph_on_change`.
- Positions are stored in the `_diagram` property of the behavior configuration: `graph`, `nodes` by node alias and `edges` by `from_node:from_port>to_node:to_port`.
- Nothing is written before the graph is saved. Action edges are edited in the default editor of `exface.Core.OBJECT_ACTION`; changed actions are saved together with the behavior in one transaction. Edges of actions without a model (e.g. `exface.Core.UpdateData`) cannot be edited.
- The graph properties are edited in the default editor of `exface.Core.OBJECT_BEHAVIORS` with the complete configuration (without `_diagram`). The graph attributes contain a hash of the graph-owned configuration (`GRAPH_CONFIG_HASH`): if it does not match the configuration from the dialog anymore, the dialog wins and nodes and edges are rebuilt. Otherwise nodes and edges win.
- Subclasses implement the conversion between the behavior configuration and the graph (`buildGraphUxon()`, `buildConfigFromGraph()`) and the node editor dialog.

Graphs can restrict the NodeEditor via `getEditorOptions()` (`NodeEditorOptions`): `draw_edges`, `delete_edges`, `add_nodes`, `delete_nodes` and `render_graph_on_change`. Edges, that cannot be edited, export `editable: false` - for generic edges this is set via `GenericEdge::setEditable()`.

Each prototype also defines the rules for its automatic layout via `getLayoutRules()` (`GraphLayoutRules`): direction, start/end nodes in separate columns, port order and avoiding overlapping edges. `StateMachineBehaviorGraph` puts start states on the very left and end states on the very right. See [automatic layout](../Facades/Common_JS_libraries/NodeEditor.md#automatic-layout).

Use the object action `exface.Core.BehaviorGraphDialog` to show a behavior graph. Its button is hidden for behaviors without graph via `=IsA(BEHAVIOR, 'exface/Core/Interfaces/Workflows/NodeGraphImplementationInterface')`.
