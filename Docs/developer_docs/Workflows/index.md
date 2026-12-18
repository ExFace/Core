# Workflows and node graphs

## Quick links

- [NodeEditor widget](../Facades/Common_JS_libraries/NodeEditor.md)

## Groups with built-in parts: loops

A group node can have *pinned* nodes: built-in parts, that the NodeEditor creates and places automatically on the inner left or right edge of the group. Users cannot move or delete them - they go away with their group.

The `GenericLoopNode` (a placeholder for a loop over data rows) uses this:

- A `StartLoopNode` is pinned to the left edge and shown as a bare icon. It is connected to the in-port of the loop and starts every iteration. Nodes inside the loop connect to its out-port `item`.
- Every out-port of the loop (except the failure port `failed`, see `failure_port_alias`) has a collector pinned to the right edge. It aggregates the results of all iterations and is connected to the out-port. The default is the `LastValueNode`, the `CountNode` is another one. Select collectors per port in `collectors`. Every collector prototype decides, what to return for zero iterations (`value_if_empty`).
- Loops can be nested: the pinned nodes of an inner loop stay inside it.

The loop tells the editor which pinned nodes it needs (`required_members`). The editor creates missing ones when the loop is added or changed and removes those, whose port is gone. To make another group work this way, override `getRequiredMembers()` and `getGroupKind()` of the `AbstractGraphNode`. Pinned nodes override `getPinnedSide()` and `getPinnedPortAlias()`.