# NodeEditor widget

The NodeEditor is a special widget to visualize and edit [Workflows and node graphs](../../Workflows/index.md)

## Architecture

## Files

## Group sizes and edge handles

- A group grows automatically to fit its members, but it **never shrinks by itself**: the size it has reached is saved in the `diagram` of the group and is its minimum size from then on. Moving a member back does not shrink the group.
- Selecting a group shows resize handles on its borders and corners. A group cannot be made smaller than its members (and the gates of loops) require - it snaps back to that size.
- Waypoint handles are only shown for selected edges, that are long enough (150 px) or already have waypoints. Short edges always use the automatic route.

## Node shapes

Simple nodes can set `shape` to `start` (pointed to the right) or `end` (pointed to the left) to mark the beginning and end of a workflow. The default is `rounded`. Start and end nodes (`SketchStartNode`, `SketchEndNode`) get these shapes automatically. Pointed shapes are drawn as an `outline` path over a transparent rectangle, so selecting and dragging still use the whole bounding box. The content moves away from the tip; ports on the pointed side sit at the tip, so it should only have a single port.

## Ports and gates

Simple nodes have small `ports`, groups and loops have big `gates` with an icon - see [ports and gates](../../Workflows/index.md#ports-and-gates).

- Hovering a port or gate shows its name, alias and description as tooltip. The name is also printed next to it if it has one (or if there are multiple regular ports on the same side).
- Right-clicking a port or gate opens a menu to move it to another side of its node. The change is applied to the `ports` or `gates` of the node (and its stored configuration) and passed through `node/render` like every other node change, so it can be undone.
- The icon inside a gate is its `icon`, the default of its group (`gate_icons` in the node data) or the first letter of its name.

## Implications

[Implications](../../Workflows/index.md#implications) of a node are drawn as small circles with an icon (or the first letter of their name). They are deliberately secondary to the flow: small, white with a thin outline in the color of their node and a muted icon. Hovering highlights them and shows their name and description.

- By default they sit in a row on the top border of their node (right-aligned). Dragging one places it anywhere around the node - the position is saved relative to the node in its `diagram.implications`. A dotted tether shows, which node an implication belongs to once it is detached from the border.
- They are embedded into their node (X6 `addChild()`), so they move together with it. They are rebuilt from the node data on every render, so deleting a node deletes its implications.
- Implications cannot be selected or connected. Clicking one selects its node, double-clicking opens the editor of the node and right-clicking opens the menu of the node.
- The regular edge router ignores them (`excludeShapes`), so edges do not route around them.

## Editor options and edge labels

Graphs can restrict the editor via `editor_options` in the graph data (see [behavior graphs](../../Workflows/index.md#graphs-of-behaviors-and-other-model-components)):

- `draw_edges`, `delete_edges`, `add_nodes`, `delete_nodes` - `false` disables the corresponding tools, shortcuts and context menu items. Without `add_nodes` the node library is hidden.
- `render_graph_on_change` - after applying a node, edge or graph dialog the editor sends the whole model to `workflow/render` and replaces the graph with the result. Use it if the server derives nodes, ports or edges from each other.
- Edges with `editable: false` cannot be opened in the edge editor.
- Selected edges are covered by their waypoint tools, which swallow the second click of a double-click. The editor catches it in the capture phase (`mousedown` with `detail: 2`) and opens the edge editor instead of adding a waypoint.

Edges with an `icon` show it in a small bubble in the middle followed by the wrapped name of the edge. Unknown icons fall back to a default icon. The automatic layout reserves space for edge labels.

## Automatic layout

The automatic layout (on "Auto layout" and when a graph without positions is opened) uses Dagre and the layout rules of the graph prototype - `layout` in the graph data, see `NodeGraphInterface::getLayoutRules()` and `GraphLayoutRules`:

- `direction` - `LR` or `TB`. The default direction of the editor; choosing a direction in the toolbar overrides it.
- `start_nodes_first` / `end_nodes_last` - start/end nodes (`shape` `start`/`end`) get a column of their own before/after all other nodes. Each of them is placed close to the nodes it is connected to.
- `port_order: by_position` - ports on each side of a node are sorted by the position of the nodes they are connected to, so edges do not cross right next to the node. The order is computed on every rendering - it is not saved.
- `avoid_edge_overlaps` - after X6 routed the edges (`manhattan`), `nudgeRoutes()` moves overlapping parts of different edges to parallel lanes (`EDGE_LANE_SPACING`). Segments at ports get a short jog, so edges ending at the same port only meet right in front of it. Edge labels are then moved along their edges to avoid other labels and nodes. Both only affect the canvas: they are recomputed on every rendering, restored while dragging nodes and never saved. Edges with manual waypoints are not changed.
- `node_spacing`, `rank_spacing` - distances between nodes across and along the flow.

Edges can still cross - Dagre minimizes crossings, but graphs with many back-edges (e.g. rollbacks in state machines) cannot be drawn without them.

## Copying and pasting entire graphs

The toolbar has two buttons to share a whole graph as JSON:

- **Copy** puts the JSON of the graph - including unsaved changes - on the clipboard. It also works in read-only editors.
- **Paste** opens a dialog for the copied JSON and replaces all nodes, connections and the configuration (e.g. node templates) of the open graph. Nothing is saved yet - the result can be undone and becomes permanent with the regular save button.

The identity of the open graph (record, alias, version, name) is kept. The server (`workflow/import` route of the `NodeEditorApi`, `NodeGraphInterface::replaceContents()`) drops the storage attributes (UIDs, timestamps) of the pasted nodes and edges, so they are created as new records on save and the old ones are deleted. The pasted graph must be of the same prototype as the open one (or of a parent prototype).

## Facade integration

### Busy indicators (spinners)

The editor does not use the global busy icon of the facade, because most facades have only one shared instance, which gets closed by whatever else finishes loading at the same time (e.g. the dialog containing the editor). Instead, it shows local spinners, that only block the part of the UI, that is actually waiting for the server:

| Spinner | What is blocked | Created by | CSS classes |
| --- | --- | --- | --- |
| Editor | the entire editor while a graph is loaded or saved | `NodeEditorTrait::buildJsBusyIconShow()` / `buildJsBusyIconHide()` | `.exf-ne-busy`, `.exf-ne-busy-spinner` |
| Library | only the node library while the templates are (re)loaded | `exfNodeEditor.loadLibrary()` | `.exf-ne-busy-library` (in addition to the editor classes) |
| Node | a single node while the server renders it after editing - it cannot be edited or moved meanwhile | `exfNodeEditor._setNodeBusy()` | `.exf-ne-node-busy`, `.exf-ne-node-busy-spinner` |

All spinners are styled in `exfNodeEditor.css`, so a facade can adjust their look by overriding these classes in its own stylesheet - e.g. to use its own colors, sizes or animation. The CSS must not change the position or size of the overlays: they are placed by the editor.

- The editor spinner is an HTML overlay inside the editor. Facades can also override `buildJsBusyIconShow()` and `buildJsBusyIconHide()` in their element class to render something completely different. Calls are counted, so the spinner is removed only after every `show` was followed by a `hide`.
- The library spinner is an HTML overlay, whose width is set by the JS to the width of the library column.
- The node spinner is an SVG group (a `rect` for the dimmed background and a `circle` for the spinning arc) inside the SVG of the node, so it scales with the zoom of the graph. Style it via SVG properties (`fill`, `stroke`, `stroke-dasharray`), not via `width`/`height`.