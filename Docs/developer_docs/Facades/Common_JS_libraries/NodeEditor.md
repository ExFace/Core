# NodeEditor widget

The NodeEditor is a special widget to visualize and edit [Workflows and node graphs](../../Workflows/index.md)

## Architecture

## Files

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