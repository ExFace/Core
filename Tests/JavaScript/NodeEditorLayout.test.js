// Run with node --test Tests\JavaScript\NodeEditorLayout.test.js (requires the Composer vendor tree).
const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {join} = require('node:path');
const {createContext, runInContext} = require('node:vm');

// Dagre and graphlib are browser builds, that register globals like in the page
const ctx = createContext({structuredClone});
for (const lib of ['dagrejs--graphlib/dist/graphlib.js', 'dagrejs--dagre/dist/dagre.js']) {
    runInContext(readFileSync(join(__dirname, '../../../../npm-asset', lib), 'utf8'), ctx);
}
runInContext(readFileSync(join(__dirname, '../../Facades/AbstractAjaxFacade/js/nodeEditor/exfNodeEditor.js'), 'utf8'), ctx);
const {layout} = ctx.exfNodeEditor;
// Results of the vm context have foreign prototypes - compare them as plain JSON
const nudgeRoutes = (routes, spacing) => JSON.parse(JSON.stringify(ctx.exfNodeEditor.nudgeRoutes(routes, spacing)));

function node(alias, shape) {
    return {alias, shape, ports: [{alias: 'in', direction: 'in'}, {alias: 'out', direction: 'out'}]};
}

function edge(from, to) {
    return {from_node_alias: from, from_port_alias: 'out', to_node_alias: to, to_port_alias: 'in'};
}

// A state machine with back-edges into the start state and several states leading to the same end state
function stateMachine(rules) {
    return {
        layout: rules,
        nodes: [node('a', 'start'), node('b', 'rect'), node('c', 'rect'), node('closed', 'end'), node('canceled', 'end')],
        edges: [edge('a', 'b'), edge('b', 'a'), edge('b', 'c'), edge('c', 'b'), edge('c', 'closed'), edge('a', 'canceled'), edge('b', 'canceled')]
    };
}

test('start nodes get the first column and end nodes the last one', () => {
    const graph = layout.arrange(stateMachine({start_nodes_first: true, end_nodes_last: true}));
    const x = Object.fromEntries(graph.nodes.map((n) => [n.alias, n.diagram.x]));
    for (const alias of ['b', 'c']) {
        assert.ok(x.a < x[alias], `start node left of ${alias}`);
        assert.ok(x.closed > x[alias] && x.canceled > x[alias], `end nodes right of ${alias}`);
    }
    assert.equal(x.closed, x.canceled, 'end nodes share their column');
    const y = Object.fromEntries(graph.nodes.map((n) => [n.alias, n.diagram.y]));
    assert.notEqual(y.closed, y.canceled, 'end nodes in the same column do not overlap');
});

test('direction TB uses the vertical axis', () => {
    const graph = layout.arrange(stateMachine({direction: 'TB', start_nodes_first: true, end_nodes_last: true}));
    const y = Object.fromEntries(graph.nodes.map((n) => [n.alias, n.diagram.y]));
    assert.ok(y.a < y.b && y.c < y.closed);
});

test('without rules start and end nodes stay where dagre puts them', () => {
    const graph = layout.arrange(stateMachine(undefined));
    const x = Object.fromEntries(graph.nodes.map((n) => [n.alias, n.diagram.x]));
    assert.ok(x.canceled < x.closed, 'canceled is placed right after its first predecessor');
});

test('overlapping segments of different routes are moved to parallel lanes', () => {
    // Two routes sharing the horizontal segment y=100 from x=50 to x=150
    const routes = [
        {points: [{x: 0, y: 0}, {x: 50, y: 0}, {x: 50, y: 100}, {x: 150, y: 100}, {x: 150, y: 0}, {x: 200, y: 0}]},
        {points: [{x: 0, y: 200}, {x: 50, y: 200}, {x: 50, y: 100}, {x: 150, y: 100}, {x: 150, y: 200}, {x: 200, y: 200}]}
    ];
    const [upper, lower] = nudgeRoutes(routes, 10);
    assert.deepEqual(upper.map((p) => p.y), [0, 0, 95, 95, 0, 0], 'the route coming from above takes the upper lane');
    assert.deepEqual(lower.map((p) => p.y), [200, 200, 105, 105, 200, 200]);
    assert.deepEqual(upper[0], {x: 0, y: 0}, 'routes still start at their ports');
});

test('segments at ports get a jog, fixed and separate routes are not changed', () => {
    // Both routes end with the same horizontal segment at the shared target port (200, 100)
    const routes = [
        {points: [{x: 0, y: 0}, {x: 100, y: 0}, {x: 100, y: 100}, {x: 200, y: 100}]},
        {points: [{x: 0, y: 200}, {x: 100, y: 200}, {x: 100, y: 100}, {x: 200, y: 100}]},
        {points: [{x: 0, y: 300}, {x: 200, y: 300}]},
        {points: [{x: 0, y: 400}, {x: 200, y: 400}], fixed: true}
    ];
    const result = nudgeRoutes(routes, 10);
    assert.deepEqual(result[0].slice(-3), [{x: 186, y: 95}, {x: 186, y: 100}, {x: 200, y: 100}], 'jog right in front of the target');
    assert.equal(result[2], null);
    assert.equal(result[3], null);
});
