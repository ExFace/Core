/**
 * exfNodeEditor - interactive editor for node graphs and workflows based on AntV X6 and Dagre.
 * 
 * The editor works with the JSON model of a node graph as produced by the server (see `NodeGraphInterface`):
 * 
 * ```
 * {
 *     "class": "\\exface\\Core\\Workflows\\GenericWorkflow",
 *     "name": "...",
 *     "attributes": {"UID": "...", "MODIFIED_ON": "...", ...},
 *     "nodes": [{"alias": "review", "name": "Review", "ports": [...], "diagram": {"x": 0, "y": 0}, "attributes": {...}}],
 *     "edges": [{"from_node_alias": "a", "from_port_alias": "out", "to_node_alias": "b", "to_port_alias": "in", "diagram": {"vertices": []}}],
 *     "diagram": {}
 * }
 * ```
 * 
 * Node positions (`diagram.x/y`) and edge waypoints (`diagram.vertices`) are absolute canvas coordinates. Groups
 * wrap their members automatically.
 * 
 * All changes are kept in memory (with undo/redo) until the graph is saved explicitly. The editor does not know,
 * how to talk to the server or how to open editor dialogs - this is provided by the facade via options:
 * 
 * - `api(route, payload)` - must return a Promise resolving with the parsed JSON response of the NodeEditor API
 * route (e.g. `workflow/load`, `node/render`). On errors the promise must be rejected with an object like
 * `{status, statusText, responseText}` or an `Error`.
 * - `onEdit(kind, item, editor)` - opens an editor dialog for a `node`, an `edge` or the `graph`. Return `true` if 
 * a dialog was opened. The dialog must pass its data back via `editor.applyEditorData(data)` when the user 
 * confirms it. If not provided (or `false` is returned), a simple built-in editor is used.
 * - `onError(error)` - shows errors, `onChange(editor)` - called after every change, `onBusy(bool, route)`.
 * - `onEffects(effects)` - called after saving with the action effects (`effected_object`, `handles_changes`) of all 
 * objects changed on the server - allows other widgets to refresh.
 * - `semanticColors` - CSS colors for semantic color names of the facade like `~ERROR` or `~OK`
 * 
 * The graph model may contain `editor_options` to restrict the editor (all allowed by default): `draw_edges`, 
 * `delete_edges`, `add_nodes`, `delete_nodes`. If `render_graph_on_change` is `true`, the server renders the whole
 * graph (route `workflow/render`) after every change made in an editor dialog - e.g. because the edges are derived
 * from the configuration of the nodes. Edges with `editable: false` cannot be edited.
 * 
 * The optional `layout` of the graph model contains the rules for the automatic layout - see `layoutRulesOf()`.
 * 
 * Usage:
 * 
 * ```
 * var oEditor = exfNodeEditor.create(document.getElementById('my_editor'), {
 *     api: function(sRoute, oPayload) { return fetch(...).then(r => r.json()); },
 *     readOnly: false
 * });
 * oEditor.load('my.App.MyWorkflow');
 * ```
 * 
 * Requires the globals `X6` (AntV X6 3.x) and `dagre` (@dagrejs/dagre).
 * 
 * @author Andrej Kabachnik
 */
(function (oRoot) {
    "use strict";

    var NODE_WIDTH = 220;
    var NODE_HEIGHT = 88;
    // Distance between parallel edges spread apart by the layout rule `avoid_edge_overlaps`
    var EDGE_LANE_SPACING = 20;
    var GROUP_HEADER = 40;
    var GROUP_PADDING = 24;
    var GROUP_MIN_WIDTH = 320;
    var GROUP_MIN_HEIGHT = 180;
    // Gates (e.g. start and collectors of a loop) are ports of a group, that connect both sides of its border:
    // the outside workflow and the members inside the group. They are drawn as big bubbles with an icon inside.
    var GATE_RADIUS = 13;
    // Space kept free inside the group next to its gates
    var GATE_LANE = GATE_RADIUS + 36;
    // Minimum distance between gates on the same side
    var GATE_MIN_PITCH = 64;
    // Edges shorter than this (in px) get no waypoint handles
    var EDGE_HANDLES_MIN_LENGTH = 150;
    var GRID = 10;
    // Depth of the tip of pointed node shapes (`start` and `end`)
    var NODE_TIP = 22;
    var HISTORY_MAX = 100;
    var SHAPE_NODE = 'exf-ne-node';
    var SHAPE_GROUP = 'exf-ne-group';
    // Implications are small circles attached to their node. They are deliberately small and muted to keep the
    // focus on the flow: white with a thin outline in the color of their node and a slate icon.
    var SHAPE_IMPLICATION = 'exf-ne-implication';
    var IMPLICATION_RADIUS = 11;
    // Default placement: in a row on the top border of the node starting this far from its right edge
    var IMPLICATION_INSET = 20;
    var IMPLICATION_PITCH = 26;
    var COLOR_IMPLICATION = '#475569';
    var COLOR_TETHER = '#94a3b8';
    // Edge labels: long names are wrapped to two lines of this width, icons are drawn in a bubble of this size
    var EDGE_LABEL_MAX_WIDTH = 160;
    var EDGE_LABEL_LINE_HEIGHT = 12;
    var EDGE_ICON_SIZE = 16;
    var EDGE_ICON_DEFAULT = 'bolt';
    var COLOR_DEFAULT = '#2563eb';
    var COLOR_GROUP = '#7c3aed';
    var COLOR_EDGE = '#64748b';
    var SIDES = ['left', 'right', 'top', 'bottom'];

    var DEFAULT_TRANSLATIONS = {
        UNDO: 'Undo', REDO: 'Redo', SAVE: 'Save', RESET: 'Reload (discard changes)',
        EDIT: 'Edit', EDIT_GRAPH: 'Edit properties', CLONE: 'Clone', DELETE: 'Delete', SAVE_AS_TEMPLATE: 'Save as template',
        AUTO_LAYOUT: 'Auto layout', LAYOUT_LR: 'Left to right', LAYOUT_TB: 'Top to bottom', RESET_ROUTES: 'Reset connection routes',
        ALIGN: 'Align', ALIGN_LEFT: 'Align left', ALIGN_CENTER: 'Align centers', ALIGN_RIGHT: 'Align right',
        ALIGN_TOP: 'Align top', ALIGN_MIDDLE: 'Align middles', ALIGN_BOTTOM: 'Align bottom',
        EXPORT: 'Export', EXPORT_PNG: 'Download as PNG', EXPORT_JSON: 'Download as JSON',
        COPY_GRAPH: 'Copy entire workflow as JSON', COPIED: 'Workflow copied to the clipboard',
        COPY_FAILED: 'Cannot access the clipboard. Please use "Download as JSON" instead.',
        PASTE_GRAPH: 'Paste workflow from JSON (replaces everything)',
        PASTE_LABEL: 'Paste the copied workflow JSON here. All nodes and connections of this graph will be replaced as soon as you save.',
        PASTE_INVALID: 'This is not the JSON of a workflow!',
        ZOOM_IN: 'Zoom in', ZOOM_OUT: 'Zoom out', FIT: 'Fit to screen', MAXIMIZE: 'Maximize', RESTORE: 'Restore size',
        LIBRARY: 'Nodes', LIBRARY_HINT: 'Drag a node onto the canvas or click it to add it.', LIBRARY_EMPTY: 'No node templates available',
        DETAILS: 'Details', TYPE: 'Type', ALIAS: 'Alias', NAME: 'Name', DESCRIPTION: 'Description', PORTS: 'Ports', GATES: 'Gates', IMPLICATIONS: 'Implications', GROUP: 'Group', ACTION: 'Action',
        FROM: 'From', TO: 'To', VERSION: 'Version', NODES: 'Nodes', EDGES: 'Connections',
        PORT_IN: 'in', PORT_OUT: 'out',
        PORT_POSITION: 'Move port to', PORT_LEFT: 'Left', PORT_RIGHT: 'Right', PORT_TOP: 'Top', PORT_BOTTOM: 'Bottom',
        EMPTY_CANVAS: 'This graph is empty', EMPTY_CANVAS_HINT: 'Drag nodes from the library on the left onto the canvas. Connect them by dragging from an out-port to an in-port.',
        UNSAVED_CHANGES: 'Unsaved changes', SAVED: 'Saved', LOADING: 'Loading...', READ_ONLY: 'Read-only',
        CONFIRM_RESET: 'Discard all unsaved changes and reload the graph?',
        TEMPLATE_GROUP_PROMPT: 'Template group', TEMPLATE_GROUP_DEFAULT: 'My templates',
        OK: 'OK', CANCEL: 'Cancel', CONFIGURATION: 'Configuration (JSON)', INVALID_JSON: 'Invalid JSON',
        HELP: 'Double-click to edit. Shift-drag to select multiple nodes. Alt-drag or mouse wheel to pan, Ctrl + wheel to zoom.',
        ROUTING_WARNING: 'Some connections cannot avoid nearby nodes. Move nodes apart or use auto layout.',
        MULTIPLE_SELECTED: '%n% elements selected'
    };

    var XHTML = 'http://www.w3.org/1999/xhtml';
    var aNodeMarkup = [
        { tagName: 'rect', selector: 'body' },
        { tagName: 'path', selector: 'outline' },
        { tagName: 'rect', selector: 'header' },
        { tagName: 'rect', selector: 'accent' },
        { tagName: 'rect', selector: 'badge' },
        { tagName: 'foreignObject', selector: 'iconBox', children: [
            { ns: XHTML, tagName: 'div', selector: 'iconWrap', children: [
                { ns: XHTML, tagName: 'i', selector: 'icon' }
            ]}
        ]},
        { tagName: 'text', selector: 'title' },
        { tagName: 'text', selector: 'caption' },
        { tagName: 'text', selector: 'description' }
    ];
    var bShapesRegistered = false;

    function registerShapes() {
        if (bShapesRegistered) {
            return;
        }
        X6.Graph.registerNode(SHAPE_NODE, { inherit: 'rect', markup: aNodeMarkup }, true);
        X6.Graph.registerNode(SHAPE_GROUP, { inherit: 'rect', markup: aNodeMarkup }, true);
        X6.Graph.registerNode(SHAPE_IMPLICATION, {
            inherit: 'circle',
            markup: [
                { tagName: 'circle', selector: 'body', className: 'exf-ne-implication-circle' },
                { tagName: 'text', selector: 'glyph' },
                { tagName: 'image', selector: 'svg' }
            ]
        }, true);
        bShapesRegistered = true;
    }

    /**
     * Returns the SVG path of a pointed node outline or NULL for the default rounded rectangle
     *
     * `start` is pointed to the right like an arrow, `end` is pointed to the left. The flat side keeps
     * rounded corners like regular nodes.
     */
    function nodeOutlinePath(sShape, iWidth, iHeight) {
        var r = 10;
        var t = NODE_TIP;
        var h2 = iHeight / 2;
        switch (sShape) {
            case 'start':
                return 'M' + r + ',0 H' + (iWidth - t) + ' L' + iWidth + ',' + h2 + ' L' + (iWidth - t) + ',' + iHeight
                    + ' H' + r + ' Q0,' + iHeight + ' 0,' + (iHeight - r) + ' V' + r + ' Q0,0 ' + r + ',0 Z';
            case 'end':
                return 'M0,' + h2 + ' L' + t + ',0 H' + (iWidth - r) + ' Q' + iWidth + ',0 ' + iWidth + ',' + r
                    + ' V' + (iHeight - r) + ' Q' + iWidth + ',' + iHeight + ' ' + (iWidth - r) + ',' + iHeight + ' H' + t + ' Z';
        }
        return null;
    }

    function clone(oValue) {
        return oValue === undefined ? undefined : JSON.parse(JSON.stringify(oValue));
    }

    function escapeHtml(sText) {
        return String(sText === null || sText === undefined ? '' : sText)
            .replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
    }

    /**
     * Returns true if the icon is an SVG: either explicitly via icon_set `svg` / `svg_colored` or because
     * the icon value is SVG markup.
     */
    function isSvgIcon(sIcon, sIconSet) {
        if (!sIcon) {
            return false;
        }
        return sIconSet === 'svg' || sIconSet === 'svg_colored' || /^\s*<svg[\s>]/i.test(sIcon);
    }

    /**
     * Returns a data URL to show SVG markup in an SVG `image` - monochrome icons are painted in the given color
     *
     * Like `svgIconStyle()`, this does not execute scripts in the SVG.
     */
    function svgImageUrl(sSvg, sColor) {
        var sMarkup = String(sSvg).trim();
        if (!/<svg[^>]+xmlns\s*=/i.test(sMarkup)) {
            sMarkup = sMarkup.replace(/<svg/i, '<svg xmlns="http://www.w3.org/2000/svg"');
        }
        if (sColor && !/<svg[^>]*\sfill\s*=/i.test(sMarkup)) {
            sMarkup = sMarkup.replace(/<svg/i, '<svg fill="' + String(sColor).replace(/"/g, '') + '"');
        }
        return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(sMarkup);
    }

    /**
     * Returns CSS properties (camel-cased) to render SVG markup as an icon.
     *
     * The SVG is used as a CSS mask for the current text color by default (like the facades do for `svg`
     * icon sets) or as a background image with its own colors for `svg_colored`. Neither executes scripts
     * in the SVG, so no further sanitizing is needed.
     */
    function svgIconStyle(sSvg, sIconSet) {
        var sMarkup = String(sSvg).trim();
        if (!/<svg[^>]+xmlns\s*=/i.test(sMarkup)) {
            sMarkup = sMarkup.replace(/<svg/i, '<svg xmlns="http://www.w3.org/2000/svg"');
        }
        var sUrl = 'url("data:image/svg+xml;charset=utf-8,' + encodeURIComponent(sMarkup) + '")';
        if (sIconSet === 'svg_colored') {
            return { backgroundImage: sUrl };
        }
        return { maskImage: sUrl, WebkitMaskImage: sUrl };
    }

    /**
     * Returns the HTML of an icon: an <i> with the CSS classes of the icon set or an SVG icon
     */
    function iconHtml(sIcon, sIconSet, fnIconClass) {
        if (!isSvgIcon(sIcon, sIconSet)) {
            return '<i class="' + escapeHtml(fnIconClass(sIcon, sIconSet)) + '"></i>';
        }
        var oStyle = svgIconStyle(sIcon, sIconSet);
        var sStyle = Object.keys(oStyle).map(function (sProp) {
            return sProp.replace(/[A-Z]/g, function (c) { return '-' + c.toLowerCase(); }) + ':' + oStyle[sProp];
        }).join(';');
        return '<i class="exf-ne-svg-icon' + (sIconSet === 'svg_colored' ? ' exf-ne-svg-colored' : '') + '" style="' + escapeHtml(sStyle) + '"></i>';
    }

    function shortClassName(sClass) {
        if (!sClass) {
            return '';
        }
        var aParts = String(sClass).replace(/\.php$/i, '').split(/[\\\/]/);
        return aParts[aParts.length - 1];
    }

    var oWrapContext = null;

    /**
     * Returns the width of the text in px in the given CSS font
     */
    function measureText(sText, sFont) {
        if (!oWrapContext) {
            oWrapContext = document.createElement('canvas').getContext('2d');
        }
        oWrapContext.font = sFont;
        return oWrapContext.measureText(String(sText === null || sText === undefined ? '' : sText)).width;
    }

    /**
     * Wraps text at word boundaries into at most iMaxLines lines no wider than fMaxWidth (px) in the given
     * CSS font. Words longer than a line are broken by characters. If the text does not fit, the last line
     * ends with an ellipsis. Returns the lines joined by "\n" (the format SVG text attributes understand).
     */
    function wrapText(sText, fMaxWidth, iMaxLines, sFont) {
        if (!oWrapContext) {
            oWrapContext = document.createElement('canvas').getContext('2d');
        }
        oWrapContext.font = sFont;
        var fnFits = function (sLine) { return oWrapContext.measureText(sLine).width <= fMaxWidth; };
        var aLines = [];
        String(sText === null || sText === undefined ? '' : sText).split(/\r?\n/).forEach(function (sParagraph) {
            var sLine = '';
            sParagraph.split(/\s+/).filter(Boolean).forEach(function (sWord) {
                var sCandidate = sLine ? sLine + ' ' + sWord : sWord;
                if (fnFits(sCandidate)) {
                    sLine = sCandidate;
                    return;
                }
                if (sLine) {
                    aLines.push(sLine);
                }
                // Break words, that do not fit on a line of their own, by characters
                while (!fnFits(sWord) && sWord.length > 1) {
                    var iLen = sWord.length - 1;
                    while (iLen > 1 && !fnFits(sWord.substr(0, iLen))) {
                        iLen--;
                    }
                    aLines.push(sWord.substr(0, iLen));
                    sWord = sWord.substr(iLen);
                }
                sLine = sWord;
            });
            if (sLine) {
                aLines.push(sLine);
            }
        });
        if (aLines.length > iMaxLines) {
            var sLast = aLines[iMaxLines - 1] + '\u2026';
            while (sLast.length > 1 && !fnFits(sLast)) {
                sLast = sLast.substr(0, sLast.length - 2) + '\u2026';
            }
            aLines = aLines.slice(0, iMaxLines - 1);
            aLines.push(sLast);
        }
        return aLines.join('\n');
    }

    /**
     * Returns the approximate size of the label of an edge for the automatic layout (Dagre `width`, `height`, `labelpos`)
     */
    function estimateEdgeLabelSize(oEdge) {
        if (!oEdge || (!oEdge.name && !oEdge.icon)) {
            return {};
        }
        var fTextWidth = oEdge.name ? Math.min(EDGE_LABEL_MAX_WIDTH, String(oEdge.name).length * 5.5) : 0;
        var bTwoLines = oEdge.name && String(oEdge.name).length * 5.5 > EDGE_LABEL_MAX_WIDTH;
        return {
            width: fTextWidth + (oEdge.icon ? EDGE_ICON_SIZE + 5 : 0) + 16,
            height: (bTwoLines ? 2 * EDGE_LABEL_LINE_HEIGHT : EDGE_ICON_SIZE) + 10,
            labelpos: 'c'
        };
    }

    /**
     * Returns the layout rules of a graph model (`layout`) with defaults for missing options
     * 
     * - `direction` - `LR` (left to right) or `TB` (top to bottom)
     * - `start_nodes_first` / `end_nodes_last` - put start/end nodes in columns of their own at the beginning/end
     * - `port_order` - `fixed` (as in the node data) or `by_position` (sorted by the position of the connected nodes)
     * - `avoid_edge_overlaps` - spread edges sharing segments to parallel lanes (see `nudgeRoutes()`)
     * - `node_spacing` - space between nodes across the flow, `rank_spacing` - space between columns along the flow
     */
    function layoutRulesOf(oGraph) {
        var oRules = Object.assign({
            direction: 'LR',
            start_nodes_first: false,
            end_nodes_last: false,
            port_order: 'fixed',
            avoid_edge_overlaps: false,
            node_spacing: 50,
            rank_spacing: 100
        }, isPlainObject(oGraph && oGraph.layout) ? oGraph.layout : {});
        oRules.direction = oRules.direction === 'TB' ? 'TB' : 'LR';
        return oRules;
    }

    /**
     * Spreads overlapping parts of orthogonal edge routes apart, so edges do not share segments
     * 
     * Each route is a list of points from the source to the target. Horizontal (vertical) segments of different
     * routes with the same `y` (`x`) and overlapping extent are moved to parallel lanes `fSpacing` apart. The order
     * of the lanes follows the direction, where the routes come from and go to, to avoid unnecessary crossings.
     * Segments at the source or target only move after a short jog, so the edge still starts/ends at its port.
     * Edges ending at the same port still meet right in front of it.
     * 
     * @param {{points: {x: number, y: number}[], fixed: boolean}[]} aRoutes - routes with `fixed: true` are not moved
     * @param {number} fSpacing
     * @return {Array} - the new points of every route (same order) or NULL if a route did not change
     */
    function nudgeRoutes(aRoutes, fSpacing) {
        var JOG = 14;
        var aPoints = aRoutes.map(function (oRoute) { return simplifyRoute(oRoute.points); });
        var oBuckets = {};
        aPoints.forEach(function (aPts, iRoute) {
            for (var k = 0; k < aPts.length - 1; k++) {
                var bHorizontal = Math.abs(aPts[k].y - aPts[k + 1].y) < 0.5;
                var bVertical = Math.abs(aPts[k].x - aPts[k + 1].x) < 0.5;
                if (bHorizontal === bVertical) {
                    continue;
                }
                var sAxis = bHorizontal ? 'y' : 'x'; // the constant coordinate of the segment
                var sAlong = bHorizontal ? 'x' : 'y';
                var oSeg = {
                    route: iRoute, k: k, axis: sAxis, along: sAlong, coord: aPts[k][sAxis],
                    from: Math.min(aPts[k][sAlong], aPts[k + 1][sAlong]), to: Math.max(aPts[k][sAlong], aPts[k + 1][sAlong]),
                    // The neighbor points show, where the route comes from and goes to across the segment
                    side: ((k > 0 ? aPts[k - 1][sAxis] : aPts[k][sAxis]) + (k + 2 < aPts.length ? aPts[k + 2][sAxis] : aPts[k][sAxis])) / 2
                };
                var sKey = sAxis + Math.round(oSeg.coord);
                (oBuckets[sKey] = oBuckets[sKey] || []).push(oSeg);
            }
        });
        var aMoves = aPoints.map(function () { return []; });
        var spread = function (aCluster) {
            var aRouteIds = aCluster.map(function (oSeg) { return oSeg.route; });
            if (aRouteIds.filter(function (iId, iIdx) { return aRouteIds.indexOf(iId) === iIdx; }).length < 2) {
                return;
            }
            aCluster.sort(function (oA, oB) { return (oA.side - oB.side) || (oA.route - oB.route); });
            aCluster.forEach(function (oSeg, iLane) {
                var fOffset = (iLane - (aCluster.length - 1) / 2) * fSpacing;
                if (fOffset !== 0 && !aRoutes[oSeg.route].fixed) {
                    aMoves[oSeg.route].push({ k: oSeg.k, axis: oSeg.axis, along: oSeg.along, offset: fOffset });
                }
            });
        };
        Object.keys(oBuckets).forEach(function (sKey) {
            var aCluster = [];
            var fEnd = -Infinity;
            oBuckets[sKey].sort(function (oA, oB) { return oA.from - oB.from; }).forEach(function (oSeg) {
                // Segments only touching each other at a point do not overlap
                if (aCluster.length > 0 && oSeg.from >= fEnd - 1) {
                    spread(aCluster);
                    aCluster = [];
                    fEnd = -Infinity;
                }
                aCluster.push(oSeg);
                fEnd = Math.max(fEnd, oSeg.to);
            });
            spread(aCluster);
        });
        return aPoints.map(function (aPts, iRoute) {
            var aMovesOfRoute = aMoves[iRoute];
            if (aMovesOfRoute.length === 0) {
                return null;
            }
            var iLast = aPts.length - 1;
            var aResult = aPts.map(function (oPt) { return { x: oPt.x, y: oPt.y }; });
            // Move inner points first - source and target stay at their ports
            aMovesOfRoute.forEach(function (oMove) {
                if (oMove.k > 0) {
                    aResult[oMove.k][oMove.axis] = aPts[oMove.k][oMove.axis] + oMove.offset;
                }
                if (oMove.k + 1 < iLast) {
                    aResult[oMove.k + 1][oMove.axis] = aPts[oMove.k + 1][oMove.axis] + oMove.offset;
                }
            });
            // Add jogs to segments at the source or the target
            var aHead = [];
            var aTail = [];
            aMovesOfRoute.forEach(function (oMove) {
                var fJog;
                var oA;
                var oB;
                if (oMove.k === 0) {
                    fJog = Math.min(JOG, Math.abs(aPts[1][oMove.along] - aPts[0][oMove.along]) / 3) * (aPts[1][oMove.along] >= aPts[0][oMove.along] ? 1 : -1);
                    oA = {};
                    oA[oMove.along] = aPts[0][oMove.along] + fJog;
                    oA[oMove.axis] = aPts[0][oMove.axis];
                    oB = {};
                    oB[oMove.along] = oA[oMove.along];
                    oB[oMove.axis] = aPts[0][oMove.axis] + oMove.offset;
                    aHead = [oA, oB];
                }
                if (oMove.k === iLast - 1) {
                    fJog = Math.min(JOG, Math.abs(aPts[iLast][oMove.along] - aPts[iLast - 1][oMove.along]) / 3) * (aPts[iLast][oMove.along] >= aPts[iLast - 1][oMove.along] ? 1 : -1);
                    oA = {};
                    oA[oMove.along] = aPts[iLast][oMove.along] - fJog;
                    oA[oMove.axis] = aPts[iLast][oMove.axis] + oMove.offset;
                    oB = {};
                    oB[oMove.along] = oA[oMove.along];
                    oB[oMove.axis] = aPts[iLast][oMove.axis];
                    aTail = [oA, oB];
                }
            });
            return [aResult[0]].concat(aHead, aResult.slice(1, iLast), aTail, [aResult[iLast]]);
        });
    }

    /**
     * Removes duplicate points and points in the middle of straight lines from a route
     */
    function simplifyRoute(aPoints) {
        var aResult = [];
        (aPoints || []).forEach(function (oPt) {
            var oPrev = aResult[aResult.length - 1];
            if (oPrev && Math.abs(oPrev.x - oPt.x) < 0.5 && Math.abs(oPrev.y - oPt.y) < 0.5) {
                return;
            }
            var oPrev2 = aResult[aResult.length - 2];
            if (oPrev && oPrev2 && ((Math.abs(oPrev2.x - oPrev.x) < 0.5 && Math.abs(oPrev.x - oPt.x) < 0.5) || (Math.abs(oPrev2.y - oPrev.y) < 0.5 && Math.abs(oPrev.y - oPt.y) < 0.5))) {
                aResult[aResult.length - 1] = { x: oPt.x, y: oPt.y };
                return;
            }
            aResult.push({ x: oPt.x, y: oPt.y });
        });
        return aResult;
    }

    /**
     * Returns the side of the node, that a port is placed on (the default depends on the direction)
     */
    function portSide(oPort) {
        return oPort.position || (oPort.direction === 'out' ? 'right' : 'left');
    }

    /**
     * Returns all connectors of a node: its ports and its gates (copies marked with `gate: true`)
     * 
     * Simple nodes have `ports`, groups have `gates`. Both are connected by edges the same way - via alias.
     */
    function connectorsOf(oNode) {
        var aResult = ((oNode && oNode.ports) || []).slice();
        ((oNode && oNode.gates) || []).forEach(function (oGate) {
            aResult.push(Object.assign({ gate: true }, oGate));
        });
        return aResult;
    }

    /**
     * Returns the port or gate of a node with the given alias or NULL
     */
    function findConnector(oNode, sAlias) {
        return connectorsOf(oNode).find(function (oConn) { return oConn.alias === sAlias; }) || null;
    }

    /**
     * Returns the gates of a node, that are placed on the given side
     */
    function gatesOnSide(oNode, sSide) {
        return ((oNode && oNode.gates) || []).filter(function (oGate) { return portSide(oGate) === sSide; });
    }

    /**
     * Returns the size of the lane inside a group, that its gates need on the given side (0 if there are none)
     */
    function laneSize(oNode, sSide) {
        return gatesOnSide(oNode, sSide).length > 0 ? GATE_LANE : 0;
    }

    function portId(sDirection, sAlias) {
        return JSON.stringify([sDirection, sAlias]);
    }

    function parsePortId(sPortId) {
        try {
            return JSON.parse(sPortId);
        } catch (e) {
            return [null, null];
        }
    }

    function nodeCellId(sAlias) {
        return 'node:' + sAlias;
    }

    function implicationCellId(sNodeAlias, sImplicationAlias) {
        return 'implication:' + JSON.stringify([sNodeAlias, sImplicationAlias]);
    }

    /**
     * Returns the alias of the node, that the X6 cell represents: the node itself or the owner of an implication
     */
    function ownerAliasOf(oCell) {
        var oData = (oCell && oCell.getData()) || {};
        return oData.implication ? oData.owner : oData.alias;
    }

    function snap(fValue) {
        return Math.round(fValue / GRID) * GRID;
    }

    function isPlainObject(mValue) {
        return mValue !== null && typeof mValue === 'object' && !Array.isArray(mValue);
    }

    /**
     * The editor instance
     * 
     * @param {HTMLElement} domHost
     * @param {object} oOptions
     */
    function NodeEditor(domHost, oOptions) {
        if (typeof X6 === 'undefined') {
            throw new Error('exfNodeEditor requires AntV X6 (global "X6")!');
        }
        registerShapes();
        this._host = domHost;
        this._opts = Object.assign({
            readOnly: false,
            api: null,
            onEdit: null,
            onError: null,
            onChange: null,
            onBusy: null,
            onSaved: null,
            onEffects: null,
            canEdit: { node: true, edge: true, graph: true },
            translations: {},
            toolbar: null,
            iconClass: function (sIcon) { return sIcon ? 'fa fa-' + sIcon : ''; },
            semanticColors: {},
            confirm: null
        }, oOptions || {});
        this._opts.canEdit = Object.assign({ node: true, edge: true, graph: true }, this._opts.canEdit || {});
        this._t = Object.assign({}, DEFAULT_TRANSLATIONS, this._opts.translations || {});
        this._graphModel = this._createEmptyGraph();
        this._history = [];
        this._historyIdx = -1;
        this._savedJson = null;
        this._edgeCounter = 0;
        this._editTarget = null;
        this._library = [];
        this._layoutDirection = 'LR';
        this._rendering = false;
        this._pendingMoves = false;
        this._movedCells = new Set();
        this._changedRoutes = new Set();
        this._routingWarning = false;
        this._selection = [];
        this._maximized = false;
        this._listeners = [];
        this._buildDom();
        this._buildGraph();
        this._buildToolbar();
        this._bindKeyboard();
        this._setHistoryBaseline();
        this._render();
        this._renderLibrary();
    }

    NodeEditor.prototype = {

        // ==================== Public API ====================

        /**
         * Loads the graph with the given selector from the server (or an empty graph if no selector given)
         * 
         * @param {string|null} sSelector
         * @return {Promise}
         */
        load: function (sSelector) {
            var oEditor = this;
            this._status(this._t.LOADING);
            return this._call('workflow/load', { selector: sSelector || null }, true)
                .then(function (oGraph) {
                    oEditor._status('');
                    oEditor.setData(oGraph);
                    return oEditor.loadLibrary();
                });
        },

        /**
         * Reloads the current graph from the server discarding all changes
         * 
         * @return {Promise}
         */
        reload: function () {
            return this.load(this.getSelector());
        },

        /**
         * Replaces the graph model and resets the undo history
         * 
         * @param {object} oGraph
         * @return {NodeEditor}
         */
        setData: function (oGraph) {
            this._graphModel = this._normalizeGraph(oGraph || this._createEmptyGraph());
            this._setHistoryBaseline();
            this._editTarget = null;
            this._render([]);
            this._fit();
            this._changed();
            return this;
        },

        /**
         * Returns a copy of the current graph model in the format expected by the server
         * 
         * @return {object}
         */
        getData: function () {
            var oGraph = clone(this._graphModel);
            (oGraph.edges || []).forEach(function (oEdge) {
                delete oEdge._id;
            });
            return oGraph;
        },

        /**
         * Returns the selector of the current graph (UID) or NULL if it was not saved yet
         * 
         * @return {string|null}
         */
        getSelector: function () {
            var oAttrs = this._graphModel.attributes || {};
            return oAttrs.UID || null;
        },

        /**
         * @return {boolean}
         */
        isDirty: function () {
            return this._savedJson !== JSON.stringify(this.getData());
        },

        /**
         * @return {boolean}
         */
        isReadOnly: function () {
            return this._opts.readOnly === true;
        },

        /**
         * Saves the graph on the server and replaces the model by the canonical result (new UIDs, timestamps)
         * 
         * @return {Promise}
         */
        save: function () {
            var oEditor = this;
            if (this.isReadOnly()) {
                return Promise.resolve(this.getData());
            }
            return this._call('workflow/save', { data: this.getData() }, true)
                .then(function (oGraph) {
                    oEditor._takeEffects(oGraph);
                    var aSelected = oEditor._selection.slice();
                    oEditor._graphModel = oEditor._normalizeGraph(oGraph);
                    // Start a new history: older states have outdated timestamps and would fail to save
                    oEditor._setHistoryBaseline();
                    oEditor._render(aSelected.filter(function (oSel) { return oSel.kind === 'node'; }));
                    oEditor._status(oEditor._t.SAVED);
                    oEditor._changed();
                    if (oEditor._opts.onSaved) {
                        oEditor._opts.onSaved(oEditor.getData());
                    }
                    return oEditor.loadLibrary();
                });
        },

        /**
         * Loads the node library (templates) from the server
         * 
         * @return {Promise}
         */
        loadLibrary: function () {
            var oEditor = this;
            if (this.isReadOnly()) {
                return Promise.resolve([]);
            }
            this._setLibraryBusy(true);
            return this._call('library/load', { data: this.getData() })
                .then(function (oResult) {
                    oEditor._setLibraryBusy(false);
                    oEditor._library = (oResult && oResult.groups) || [];
                    oEditor._renderLibrary();
                    return oEditor._library;
                }, function (oError) {
                    oEditor._setLibraryBusy(false);
                    throw oError;
                });
        },

        /**
         * Shows or hides a spinner covering only the node library - the rest of the editor stays usable
         * 
         * Calls are counted, so the spinner is removed when every show was followed by a hide.
         * 
         * @param {boolean} bBusy
         * @private
         */
        _setLibraryBusy: function (bBusy) {
            var domBody = this._dom && this._dom.root ? this._dom.root.querySelector('.exf-ne-body') : null;
            if (! domBody) {
                return;
            }
            this._libraryBusy = Math.max(0, (this._libraryBusy || 0) + (bBusy ? 1 : -1));
            var domBusy = domBody.querySelector('.exf-ne-busy-library');
            if (this._libraryBusy > 0 && ! domBusy) {
                domBusy = document.createElement('div');
                domBusy.className = 'exf-ne-busy exf-ne-busy-library';
                domBusy.innerHTML = '<div class="exf-ne-busy-spinner"></div>';
                // Cover exactly the library column (the library is the first cell of the body grid)
                var domLibrary = domBody.querySelector('.exf-ne-library');
                domBusy.style.width = (domLibrary ? domLibrary.offsetWidth : 0) + 'px';
                domBody.appendChild(domBusy);
            } else if (this._libraryBusy === 0 && domBusy) {
                domBody.removeChild(domBusy);
            }
        },

        undo: function () {
            if (this._historyIdx > 0) {
                this._restoreHistory(this._historyIdx - 1);
            }
        },

        redo: function () {
            if (this._historyIdx < this._history.length - 1) {
                this._restoreHistory(this._historyIdx + 1);
            }
        },

        /**
         * Opens the editor for the selected element: a node, an edge or the graph itself if nothing is selected
         */
        editSelected: function () {
            var aSel = this._selection;
            if (aSel.length === 0) {
                this.edit('graph');
            } else if (aSel.length === 1) {
                this.edit(aSel[0].kind, aSel[0].key);
            }
        },

        /**
         * Opens the editor dialog for an element: `node` (key = alias), `edge` (key = internal edge id) or `graph`
         * 
         * @param {string} sKind
         * @param {string} [sKey]
         */
        edit: function (sKind, sKey) {
            if (this.isReadOnly() || this._opts.canEdit[sKind] === false) {
                return;
            }
            var oItem = this._getItem(sKind, sKey);
            if (!oItem || oItem.editable === false || (sKind === 'node' && this._isNodeBusy(sKey))) {
                return;
            }
            this._editTarget = { kind: sKind, key: sKey || null };
            var bHandled = false;
            if (typeof this._opts.onEdit === 'function') {
                bHandled = this._opts.onEdit(sKind, clone(oItem), this) === true;
            }
            if (!bHandled) {
                this._openBuiltInEditor(sKind, oItem);
            }
        },

        /**
         * Returns the data rows for the editor dialog of the element currently being edited
         * 
         * @param {string} [sKind] - only return data if the current edit target is of this kind
         * @return {object[]}
         */
        getEditorRows: function (sKind) {
            var oTarget = this._editTarget;
            if (!oTarget || (sKind && oTarget.kind !== sKind)) {
                return [];
            }
            var oItem = this._getItem(oTarget.kind, oTarget.key);
            return oItem ? [clone(oItem.attributes || {})] : [];
        },

        /**
         * Applies the data from an editor dialog to the element being edited
         * 
         * Accepts a data sheet like `{oId: '...', rows: [{...}]}` or a single row. The values are merged into the
         * `attributes` of the element and the server renders the resulting node/edge model. 
         * 
         * @param {object} oData
         * @return {Promise}
         */
        applyEditorData: function (oData) {
            var oEditor = this;
            var oTarget = this._editTarget;
            var oRow = (oData && Array.isArray(oData.rows)) ? oData.rows[0] : oData;
            if (!oTarget || !isPlainObject(oRow)) {
                return Promise.resolve(null);
            }
            var oItem = this._getItem(oTarget.kind, oTarget.key);
            if (!oItem) {
                return Promise.resolve(null);
            }
            var oChanged = clone(oItem);
            oChanged.attributes = Object.assign({}, isPlainObject(oChanged.attributes) ? oChanged.attributes : {}, oRow);
            switch (oTarget.kind) {
                case 'graph':
                    var oPrevGraph = { attributes: this._graphModel.attributes, name: this._graphModel.name, description: this._graphModel.description };
                    this._graphModel.attributes = oChanged.attributes;
                    if (oRow.NAME !== undefined) {
                        this._graphModel.name = oRow.NAME;
                    }
                    if (oRow.DESCRIPTION !== undefined) {
                        this._graphModel.description = oRow.DESCRIPTION;
                    }
                    if (this._allows('render_graph_on_change')) {
                        return this._renderGraph(this._selection).catch(function (oError) {
                            Object.assign(oEditor._graphModel, oPrevGraph);
                            throw oError;
                        });
                    }
                    this._commit();
                    return Promise.resolve(this._graphModel);
                case 'node':
                    this._setNodeBusy(oTarget.key, true);
                    return this._call('node/render', { data: this.getData(), node: oChanged })
                        .then(function (oNode) {
                            oEditor._setNodeBusy(oTarget.key, false);
                            oEditor._replaceNode(oTarget.key, oNode);
                            oEditor._editTarget = { kind: 'node', key: oNode.alias };
                            if (oEditor._allows('render_graph_on_change')) {
                                return oEditor._renderGraph([{ kind: 'node', key: oNode.alias }]).then(function () { 
                                    oEditor._restoreFocus();
                                    return oEditor._findNode(oNode.alias); 
                                });
                            }
                            oEditor._commit([{ kind: 'node', key: oNode.alias }]);
                            oEditor._restoreFocus();
                            return oNode;
                        }, function (oError) {
                            oEditor._setNodeBusy(oTarget.key, false);
                            throw oError;
                        });
                case 'edge':
                    delete oChanged._id;
                    return this._call('edge/render', { data: this.getData(), edge: oChanged })
                        .then(function (oEdge) {
                            oEdge._id = oTarget.key;
                            oEditor._replaceEdge(oTarget.key, oEdge);
                            if (oEditor._allows('render_graph_on_change')) {
                                return oEditor._renderGraph([{ kind: 'edge', key: oTarget.key }]).then(function () {
                                    oEditor._restoreFocus();
                                    return oEdge;
                                });
                            }
                            oEditor._commit([{ kind: 'edge', key: oTarget.key }]);
                            oEditor._restoreFocus();
                            return oEdge;
                        });
            }
            return Promise.resolve(null);
        },

        /**
         * Lets the server render the whole graph (e.g. because edges are derived from nodes) and takes over the result
         * 
         * Used after changes in editor dialogs if the graph has the editor option `render_graph_on_change`. Nodes
         * keep their positions. Selected edges stay selected as long as they still connect the same ports.
         * 
         * @param {object[]} aSelection
         * @return {Promise}
         */
        _renderGraph: function (aSelection) {
            var oEditor = this;
            // Remember the connections of selected edges - their internal ids change when the graph is replaced
            var aEdgeKeys = (aSelection || []).filter(function (oSel) { return oSel.kind === 'edge'; }).map(function (oSel) {
                var oEdge = oEditor._findEdge(oSel.key);
                return oEdge ? [oEdge.from_node_alias, oEdge.from_port_alias, oEdge.to_node_alias, oEdge.to_port_alias].join('|') : null;
            });
            return this._call('workflow/render', { data: this.getData() }, true)
                .then(function (oGraph) {
                    oEditor._graphModel = oEditor._normalizeGraph(oGraph);
                    var aNewSelection = (aSelection || []).filter(function (oSel) {
                        return oSel.kind === 'node' && oEditor._findNode(oSel.key);
                    });
                    oEditor._graphModel.edges.forEach(function (oEdge) {
                        if (aEdgeKeys.indexOf([oEdge.from_node_alias, oEdge.from_port_alias, oEdge.to_node_alias, oEdge.to_port_alias].join('|')) !== -1) {
                            aNewSelection.push({ kind: 'edge', key: oEdge._id });
                        }
                    });
                    if (oEditor._editTarget && oEditor._editTarget.kind === 'edge') {
                        var oEdited = aNewSelection.find(function (oSel) { return oSel.kind === 'edge'; });
                        oEditor._editTarget = oEdited ? { kind: 'edge', key: oEdited.key } : null;
                    }
                    oEditor._commit(aNewSelection);
                    return oEditor._graphModel;
                });
        },

        /**
         * Adds a node from a template at the given canvas coordinates (or in the middle of the visible area)
         * 
         * @param {object} oTemplate
         * @param {{x: number, y: number}} [oPoint]
         * @return {Promise}
         */
        addNode: function (oTemplate, oPoint) {
            var oEditor = this;
            if (this.isReadOnly() || !this._allows('add_nodes')) {
                return Promise.resolve(null);
            }
            var oNode = clone(oTemplate);
            delete oNode.alias;
            delete oNode.attributes;
            delete oNode.group_parent_alias;
            var bFindFreeSpot = !oPoint;
            oPoint = oPoint || this._getViewportCenter();
            oNode.diagram = isPlainObject(oNode.diagram) ? oNode.diagram : {};
            var oSize = this._getTemplateSize(oNode);
            var iWidth = oSize.width;
            var iHeight = oSize.height;
            if (bFindFreeSpot) {
                oPoint = this._findFreeSpot(oPoint, iWidth, iHeight);
            }
            oNode.diagram.x = snap(oPoint.x - iWidth / 2);
            oNode.diagram.y = snap(oPoint.y - iHeight / 2);
            var sParent = this._findGroupAt({ x: oNode.diagram.x, y: oNode.diagram.y, width: iWidth, height: iHeight }, null);
            if (sParent) {
                oNode.group_parent_alias = sParent;
            }
            return this._call('node/render', { data: this.getData(), node: oNode })
                .then(function (oRendered) {
                    oEditor._graphModel.nodes.push(oRendered);
                    oEditor._commit([{ kind: 'node', key: oRendered.alias }]);
                    oEditor._ensureVisible(oRendered.alias);
                    return oRendered;
                });
        },

        /**
         * Clones the selected node and opens its editor
         * 
         * @return {Promise}
         */
        cloneSelected: function () {
            var oEditor = this;
            var oSel = this._getSingleSelection('node');
            if (!oSel || this.isReadOnly() || !this._allows('add_nodes')) {
                return Promise.resolve(null);
            }
            var oNode = clone(this._findNode(oSel.key));
            var oDiagram = isPlainObject(oNode.diagram) ? oNode.diagram : {};
            delete oNode.alias;
            delete oNode.attributes;
            oNode.diagram = Object.assign({}, oDiagram, { x: (oDiagram.x || 0) + 40, y: (oDiagram.y || 0) + 40 });
            return this._call('node/render', { data: this.getData(), node: oNode })
                .then(function (oRendered) {
                    oEditor._graphModel.nodes.push(oRendered);
                    oEditor._commit([{ kind: 'node', key: oRendered.alias }]);
                    oEditor.edit('node', oRendered.alias);
                    return oRendered;
                });
        },

        /**
         * Deletes the selected nodes and edges
         * 
         * Edges connected to deleted nodes are deleted too. Members of deleted groups are moved to the parent
         * of the group. Nodes and edges are only deleted if the graph allows it (see `editor_options`).
         */
        deleteSelected: function () {
            if (this.isReadOnly() || this._selection.length === 0) {
                return;
            }
            var oEditor = this;
            var oGraph = this._graphModel;
            var aNodeAliases = this._allows('delete_nodes') ? this._selection.filter(function (oSel) { return oSel.kind === 'node'; }).map(function (oSel) { return oSel.key; }) : [];
            var aEdgeIds = this._allows('delete_edges') ? this._selection.filter(function (oSel) { return oSel.kind === 'edge'; }).map(function (oSel) { return oSel.key; }) : [];
            if (aNodeAliases.length === 0 && aEdgeIds.length === 0) {
                return;
            }
            aNodeAliases.forEach(function (sAlias) {
                var oNode = oEditor._findNode(sAlias);
                if (!oNode) {
                    return;
                }
                oGraph.nodes.forEach(function (oChild) {
                    if (oChild.group_parent_alias === sAlias) {
                        oChild.group_parent_alias = oNode.group_parent_alias || null;
                    }
                });
            });
            oGraph.nodes = oGraph.nodes.filter(function (oNode) {
                return aNodeAliases.indexOf(oNode.alias) === -1;
            });
            oGraph.edges = oGraph.edges.filter(function (oEdge) {
                return aEdgeIds.indexOf(oEdge._id) === -1
                    && aNodeAliases.indexOf(oEdge.from_node_alias) === -1
                    && aNodeAliases.indexOf(oEdge.to_node_alias) === -1;
            });
            this._commit([]);
        },

        /**
         * Saves the selected node as template in the node library of the graph (without saving the graph)
         * 
         * @return {Promise}
         */
        saveSelectedAsTemplate: function () {
            var oEditor = this;
            var oSel = this._getSingleSelection('node');
            if (!oSel || this.isReadOnly() || !this._allows('add_nodes')) {
                return Promise.resolve(null);
            }
            return this._prompt(this._t.SAVE_AS_TEMPLATE, this._t.TEMPLATE_GROUP_PROMPT, this._lastTemplateGroup || this._t.TEMPLATE_GROUP_DEFAULT)
                .then(function (sGroup) {
                    if (sGroup === null || sGroup === '') {
                        return null;
                    }
                    oEditor._lastTemplateGroup = sGroup;
                    return oEditor._call('library/save', { data: oEditor.getData(), node: oEditor._findNode(oSel.key), group_name: sGroup })
                        .then(function (oGraph) {
                            oEditor._takeEffects(oGraph);
                            // Only take over the template configuration - the rest of the graph remains as it is
                            oEditor._graphModel.templates_for_nodes = oGraph.templates_for_nodes;
                            oEditor._graphModel.attributes = Object.assign({}, oEditor._graphModel.attributes, { CONFIG_UXON: (oGraph.attributes || {}).CONFIG_UXON });
                            oEditor._commit();
                            return oEditor.loadLibrary();
                        });
                });
        },

        /**
         * Arranges all nodes automatically - `LR` (left to right) or `TB` (top to bottom)
         * 
         * @param {string} [sDirection]
         */
        autoLayout: function (sDirection) {
            if (this.isReadOnly()) {
                return;
            }
            if (sDirection) {
                this._layoutDirection = sDirection;
                this._layoutDirectionChosen = true;
            }
            exfNodeEditorLayout.arrange(this._graphModel, this._layoutDirection);
            this._commit(this._selection);
            this._fit();
        },

        /**
         * Removes manual waypoints from the selected edges (or all edges if none are selected)
         */
        resetRoutes: function () {
            if (this.isReadOnly()) {
                return;
            }
            var aIds = this._selection.filter(function (oSel) { return oSel.kind === 'edge'; }).map(function (oSel) { return oSel.key; });
            this._graphModel.edges.forEach(function (oEdge) {
                if ((aIds.length === 0 || aIds.indexOf(oEdge._id) !== -1) && isPlainObject(oEdge.diagram)) {
                    delete oEdge.diagram.vertices;
                    if (Object.keys(oEdge.diagram).length === 0) {
                        delete oEdge.diagram;
                    }
                }
            });
            this._commit(this._selection);
        },

        /**
         * Aligns the selected nodes: left, center, right, top, middle or bottom
         * 
         * @param {string} sMode
         */
        align: function (sMode) {
            var oEditor = this;
            var aRects = this._selection.filter(function (oSel) { return oSel.kind === 'node'; }).map(function (oSel) {
                var oCell = oEditor._x6.getCellById(nodeCellId(oSel.key));
                return oCell ? { alias: oSel.key, bbox: oCell.getBBox() } : null;
            }).filter(Boolean);
            if (this.isReadOnly() || aRects.length < 2) {
                return;
            }
            var fnMin = function (fn) { return Math.min.apply(null, aRects.map(fn)); };
            var fnMax = function (fn) { return Math.max.apply(null, aRects.map(fn)); };
            var fnAvg = function (fn) { return aRects.reduce(function (fSum, o) { return fSum + fn(o); }, 0) / aRects.length; };
            var oTargets = {
                left: fnMin(function (o) { return o.bbox.x; }),
                right: fnMax(function (o) { return o.bbox.x + o.bbox.width; }),
                center: fnAvg(function (o) { return o.bbox.x + o.bbox.width / 2; }),
                top: fnMin(function (o) { return o.bbox.y; }),
                bottom: fnMax(function (o) { return o.bbox.y + o.bbox.height; }),
                middle: fnAvg(function (o) { return o.bbox.y + o.bbox.height / 2; })
            };
            var fTarget = oTargets[sMode];
            aRects.forEach(function (oRect) {
                var oB = oRect.bbox;
                var dx = 0, dy = 0;
                switch (sMode) {
                    case 'left': dx = fTarget - oB.x; break;
                    case 'right': dx = fTarget - oB.x - oB.width; break;
                    case 'center': dx = fTarget - oB.x - oB.width / 2; break;
                    case 'top': dy = fTarget - oB.y; break;
                    case 'bottom': dy = fTarget - oB.y - oB.height; break;
                    case 'middle': dy = fTarget - oB.y - oB.height / 2; break;
                }
                oEditor._moveNodeDeep(oEditor._findNode(oRect.alias), Math.round(dx), Math.round(dy));
            });
            this._commit(this._selection);
        },

        zoom: function (fDelta) {
            this._x6.zoom(fDelta);
        },

        fit: function () {
            this._fit();
        },

        /**
         * Toggles the full-screen mode of the editor
         * 
         * @param {boolean} [bMaximize]
         */
        toggleMaximize: function (bMaximize) {
            var oEditor = this;
            this._maximized = bMaximize === undefined ? !this._maximized : bMaximize;
            this._dom.root.classList.toggle('exf-ne-maximized', this._maximized);
            this._updateToolbar();
            setTimeout(function () { oEditor.resize(); }, 0);
        },

        /**
         * Downloads the diagram as PNG image
         * 
         * @return {Promise}
         */
        exportPng: function () {
            return this._exportPng(this._graphModel.name || 'graph').catch(this._handleError.bind(this));
        },

        /**
         * Downloads the graph model as JSON file
         */
        exportJson: function () {
            var sJson = JSON.stringify(this.getData(), null, 4);
            this._download(new Blob([sJson], { type: 'application/json' }), (this._graphModel.name || 'graph') + '.json');
        },

        /**
         * Copies the entire graph (including unsaved changes) as JSON to the clipboard
         * 
         * The JSON can be pasted into another graph - also in a different installation - via `pasteGraph()`.
         * 
         * @return {Promise}
         */
        copyToClipboard: function () {
            var oEditor = this;
            return this._copyText(JSON.stringify(this.getData(), null, 4))
                .then(function () {
                    oEditor._copied = true;
                    oEditor._updateToolbar();
                    clearTimeout(oEditor._copiedTimer);
                    oEditor._copiedTimer = setTimeout(function () {
                        oEditor._copied = false;
                        oEditor._updateToolbar();
                    }, 2000);
                })
                .catch(function (oError) {
                    oEditor._handleError(new Error(oEditor._t.COPY_FAILED));
                    throw oError;
                });
        },

        /**
         * Asks for the JSON of a copied graph and replaces the entire contents of this graph by it
         * 
         * The result is not saved: it can be undone like any other change until the user saves it.
         * 
         * @return {Promise}
         */
        pasteGraph: function () {
            var oEditor = this;
            var oT = this._t;
            if (this.isReadOnly() || !this._allows('add_nodes') || !this._allows('delete_nodes')) {
                return Promise.resolve(null);
            }
            return this._modal(oT.PASTE_GRAPH, [{ name: 'json', label: oT.PASTE_LABEL, value: '', multiline: true, rows: 14, code: true, validate: function (sVal) {
                try {
                    return oEditor._isGraphJson(JSON.parse(sVal)) ? null : oT.PASTE_INVALID;
                } catch (e) {
                    return oT.INVALID_JSON + ': ' + e.message;
                }
            } }]).then(function (oValues) {
                return oValues ? oEditor.importGraph(JSON.parse(oValues.json)) : null;
            });
        },

        /**
         * Replaces nodes, edges and configuration of the graph by those of another graph (e.g. a copied one)
         * 
         * The identity of the current graph (its record, alias and name) stays the same. The server turns
         * all nodes and edges into new records, so they are only created when the graph is saved.
         * 
         * @param {object} oImported
         * @return {Promise}
         */
        importGraph: function (oImported) {
            var oEditor = this;
            if (this.isReadOnly() || !this._allows('add_nodes') || !this._allows('delete_nodes')) {
                return Promise.resolve(null);
            }
            return this._call('workflow/import', { data: this.getData(), import: oImported }, true)
                .then(function (oGraph) {
                    oEditor._graphModel = oEditor._normalizeGraph(oGraph);
                    oEditor._editTarget = null;
                    oEditor._commit([]);
                    oEditor._fit();
                    return oEditor.loadLibrary();
                });
        },

        /**
         * Adapts the canvas to the size of the host element
         */
        resize: function () {
            if (this._x6) {
                this._x6.resize();
            }
        },

        /**
         * Removes the editor and all its event listeners
         */
        destroy: function () {
            this._closeContextMenu();
            this._listeners.forEach(function (aListener) {
                aListener[0].removeEventListener(aListener[1], aListener[2], aListener[3]);
            });
            this._listeners = [];
            if (this._x6) {
                this._x6.dispose();
                this._x6 = null;
            }
            this._host.innerHTML = '';
        },

        // ==================== Model helpers ====================

        _createEmptyGraph: function () {
            return { name: '', attributes: {}, nodes: [], edges: [] };
        },

        /**
         * Makes sure the graph has all required arrays, internal edge ids and node positions
         */
        _normalizeGraph: function (oGraph) {
            var oEditor = this;
            oGraph = clone(oGraph);
            oGraph.nodes = Array.isArray(oGraph.nodes) ? oGraph.nodes : [];
            oGraph.edges = Array.isArray(oGraph.edges) ? oGraph.edges : [];
            oGraph.attributes = isPlainObject(oGraph.attributes) ? oGraph.attributes : {};
            oGraph.edges.forEach(function (oEdge) {
                oEdge._id = oEditor._newEdgeId();
            });
            // The graph prototype defines the default direction unless the user chose one explicitly
            if (!this._layoutDirectionChosen) {
                this._layoutDirection = layoutRulesOf(oGraph).direction;
            }
            var aUnplaced = oGraph.nodes.filter(function (oNode) {
                return !isPlainObject(oNode.diagram) || typeof oNode.diagram.x !== 'number' || typeof oNode.diagram.y !== 'number';
            });
            if (aUnplaced.length > 1 && aUnplaced.length === oGraph.nodes.length && typeof oRoot.dagre !== 'undefined') {
                exfNodeEditorLayout.arrange(oGraph, this._layoutDirection);
            } else {
                aUnplaced.forEach(function (oNode, iIdx) {
                    oNode.diagram = Object.assign({}, isPlainObject(oNode.diagram) ? oNode.diagram : {}, {
                        x: 40 + (iIdx % 4) * (NODE_WIDTH + 60),
                        y: 40 + Math.floor(iIdx / 4) * (NODE_HEIGHT + 60)
                    });
                });
            }
            return oGraph;
        },

        _newEdgeId: function () {
            this._edgeCounter++;
            return 'edge:' + this._edgeCounter;
        },

        _findNode: function (sAlias) {
            return this._graphModel.nodes.find(function (oNode) { return oNode.alias === sAlias; }) || null;
        },

        _findEdge: function (sId) {
            return this._graphModel.edges.find(function (oEdge) { return oEdge._id === sId; }) || null;
        },

        _getItem: function (sKind, sKey) {
            switch (sKind) {
                case 'graph': return this._graphModel;
                case 'node': return this._findNode(sKey);
                case 'edge': return this._findEdge(sKey);
            }
            return null;
        },

        _isGroup: function (oNode) {
            return !!(oNode && oNode.is_group);
        },

        /**
         * Returns TRUE if the graph allows the given editor option (see `editor_options` of the graph model)
         * 
         * @param {string} sOption - `draw_edges`, `delete_edges`, `add_nodes`, `delete_nodes` or `render_graph_on_change`
         * @return {boolean}
         */
        _allows: function (sOption) {
            var oOptions = isPlainObject(this._graphModel.editor_options) ? this._graphModel.editor_options : {};
            if (oOptions[sOption] !== undefined && oOptions[sOption] !== null) {
                return oOptions[sOption] === true;
            }
            return sOption !== 'render_graph_on_change';
        },

        /**
         * Returns TRUE if the element can be edited in a dialog
         * 
         * @param {string} sKind
         * @param {string} [sKey]
         * @return {boolean}
         */
        _canEdit: function (sKind, sKey) {
            if (this.isReadOnly() || this._opts.canEdit[sKind] === false) {
                return false;
            }
            var oItem = sKind === 'graph' ? this._graphModel : this._getItem(sKind, sKey);
            return !!oItem && oItem.editable !== false;
        },

        /**
         * Returns the CSS color for a color of the model: semantic colors like `~ERROR` are resolved via facade options
         * 
         * @param {string|null} sColor
         * @return {string|null}
         */
        _resolveColor: function (sColor) {
            if (!sColor) {
                return null;
            }
            if (String(sColor).charAt(0) === '~') {
                return this._opts.semanticColors[sColor] || null;
            }
            return sColor;
        },

        _getChildren: function (sAlias) {
            return this._graphModel.nodes.filter(function (oNode) { return (oNode.group_parent_alias || null) === sAlias; });
        },

        /**
         * Returns TRUE if sAlias is the node sAncestor or lies within it
         */
        _isInside: function (sAlias, sAncestor) {
            var oNode = this._findNode(sAlias);
            var iGuard = 0;
            while (oNode && iGuard++ < 100) {
                if (oNode.alias === sAncestor) {
                    return true;
                }
                oNode = oNode.group_parent_alias ? this._findNode(oNode.group_parent_alias) : null;
            }
            return false;
        },

        /**
         * Returns the gate of the given port of a node or NULL if the port is not a gate
         * 
         * @param {object} oNode
         * @param {string} sPortAlias
         * @return {object|null}
         */
        _findGate: function (oNode, sPortAlias) {
            return ((oNode && oNode.gates) || []).find(function (oGate) { return oGate.alias === sPortAlias; }) || null;
        },

        /**
         * Returns the X6 port ID for the end of an edge: `source` or `target`
         * 
         * Regular edges start at out-ports and end at in-ports. Gates of a group are also used from the inside:
         * an edge may start at an in-port gate (to the first members) or end at an out-port gate (from the last
         * members). Gates have a single X6 port, so these edges use the port with the other direction.
         * 
         * @param {string} sNodeAlias
         * @param {string} sPortAlias
         * @param {string} sRole - `source` or `target`
         * @return {string}
         */
        _edgePortId: function (sNodeAlias, sPortAlias, sRole) {
            var oGate = this._findGate(this._findNode(sNodeAlias), sPortAlias);
            // A gate is a single X6 port with its own direction - for edges from outside and inside alike
            return portId(oGate ? oGate.direction : (sRole === 'source' ? 'out' : 'in'), sPortAlias);
        },

        /**
         * Returns TRUE if the given edge end connects to a gate from the inside of its group
         * 
         * @param {string} sNodeAlias
         * @param {string} sPortAlias
         * @param {string} sRole - `source` or `target`
         * @return {boolean}
         */
        _isInnerGateEnd: function (sNodeAlias, sPortAlias, sRole) {
            var oGate = this._findGate(this._findNode(sNodeAlias), sPortAlias);
            return !!oGate && oGate.direction === (sRole === 'source' ? 'in' : 'out');
        },

        /**
         * Replaces a node by its rendered version and updates references if its alias changed
         */
        _replaceNode: function (sOldAlias, oNode) {
            var oGraph = this._graphModel;
            var iIdx = oGraph.nodes.findIndex(function (oItem) { return oItem.alias === sOldAlias; });
            if (iIdx === -1) {
                oGraph.nodes.push(oNode);
            } else {
                oGraph.nodes[iIdx] = oNode;
            }
            if (oNode.alias !== sOldAlias) {
                oGraph.nodes.forEach(function (oItem) {
                    if (oItem.group_parent_alias === sOldAlias) {
                        oItem.group_parent_alias = oNode.alias;
                    }
                });
                oGraph.edges.forEach(function (oEdge) {
                    if (oEdge.from_node_alias === sOldAlias) {
                        oEdge.from_node_alias = oNode.alias;
                    }
                    if (oEdge.to_node_alias === sOldAlias) {
                        oEdge.to_node_alias = oNode.alias;
                    }
                });
            }
            // Remove edges to ports and gates, that do not exist anymore
            var aPorts = connectorsOf(oNode).map(function (oPort) { return oPort.alias; });
            oGraph.edges = oGraph.edges.filter(function (oEdge) {
                if (oEdge.from_node_alias === oNode.alias && aPorts.indexOf(oEdge.from_port_alias) === -1) {
                    return false;
                }
                if (oEdge.to_node_alias === oNode.alias && aPorts.indexOf(oEdge.to_port_alias) === -1) {
                    return false;
                }
                return true;
            });
        },

        _replaceEdge: function (sId, oEdge) {
            var oGraph = this._graphModel;
            var iIdx = oGraph.edges.findIndex(function (oItem) { return oItem._id === sId; });
            if (iIdx !== -1) {
                oGraph.edges[iIdx] = oEdge;
            }
        },

        /**
         * Marks a node as busy (e.g. while the server renders it) or releases it
         * 
         * A busy node shows a local spinner and cannot be edited or moved until all busy marks are released.
         * Calls are counted per node. Busy marks are removed automatically if the node is replaced.
         * 
         * @param {string} sAlias
         * @param {boolean} bBusy
         * @private
         */
        _setNodeBusy: function (sAlias, bBusy) {
            this._busyNodes = this._busyNodes || {};
            var iCount = Math.max(0, (this._busyNodes[sAlias] || 0) + (bBusy ? 1 : -1));
            if (iCount === 0) {
                delete this._busyNodes[sAlias];
            } else {
                this._busyNodes[sAlias] = iCount;
            }
            this._renderNodeBusy(sAlias);
        },

        _isNodeBusy: function (sAlias) {
            return !!(this._busyNodes && this._busyNodes[sAlias]);
        },

        /**
         * Adds or removes the spinner overlay inside the SVG of the node depending on its busy state
         * 
         * @param {string} sAlias
         * @private
         */
        _renderNodeBusy: function (sAlias) {
            var oCell = this._x6 ? this._x6.getCellById(nodeCellId(sAlias)) : null;
            var oView = oCell ? this._x6.findViewByCell(oCell) : null;
            if (!oView) {
                return;
            }
            var SVG_NS = 'http://www.w3.org/2000/svg';
            var domOld = oView.container.querySelector('.exf-ne-node-busy');
            if (! this._isNodeBusy(sAlias)) {
                if (domOld) {
                    oView.container.removeChild(domOld);
                }
                return;
            }
            if (domOld) {
                return;
            }
            var oSize = oCell.getSize();
            var domBusy = document.createElementNS(SVG_NS, 'g');
            domBusy.setAttribute('class', 'exf-ne-node-busy');
            var domRect = document.createElementNS(SVG_NS, 'rect');
            domRect.setAttribute('width', oSize.width);
            domRect.setAttribute('height', oSize.height);
            domRect.setAttribute('rx', 10);
            domRect.setAttribute('ry', 10);
            var domSpinner = document.createElementNS(SVG_NS, 'circle');
            domSpinner.setAttribute('class', 'exf-ne-node-busy-spinner');
            domSpinner.setAttribute('cx', oSize.width / 2);
            domSpinner.setAttribute('cy', oSize.height / 2);
            domSpinner.setAttribute('r', 10);
            domBusy.appendChild(domRect);
            domBusy.appendChild(domSpinner);
            oView.container.appendChild(domBusy);
        },

        /**
         * Gives the keyboard focus back to the editor (e.g. after a dialog was closed)
         * 
         * The dialog may be closed by the facade after the data was applied, so the focus is also restored with
         * a short delay - unless the user has already moved it to another input in the meantime.
         * 
         * @private
         */
        _restoreFocus: function () {
            var oEditor = this;
            var fnFocus = function () {
                var domRoot = oEditor._dom && oEditor._dom.root;
                var domActive = document.activeElement;
                if (! domRoot || ! domRoot.isConnected) {
                    return;
                }
                if (domActive && domActive !== document.body && domActive !== domRoot && ! domRoot.contains(domActive)
                    && /^(input|textarea|select)$/i.test(domActive.tagName)) {
                    return;
                }
                domRoot.focus({ preventScroll: true });
            };
            fnFocus();
            setTimeout(fnFocus, 300);
        },

        /**
         * Moves a node and all its group members by the given offset
         */
        _moveNodeDeep: function (oNode, dx, dy) {
            var oEditor = this;
            if (!oNode) {
                return;
            }
            oNode.diagram = Object.assign({}, isPlainObject(oNode.diagram) ? oNode.diagram : {});
            oNode.diagram.x = (oNode.diagram.x || 0) + dx;
            oNode.diagram.y = (oNode.diagram.y || 0) + dy;
            this._getChildren(oNode.alias).forEach(function (oChild) {
                oEditor._moveNodeDeep(oChild, dx, dy);
            });
        },

        // ==================== History ====================

        /**
         * Saves the current size of every group in the model: groups never shrink by themselves
         * 
         * A group grows automatically to fit its members. That size must be remembered, because it is the
         * minimum size of the group from now on - otherwise the group would shrink again as soon as a member 
         * moves back.
         */
        _persistGroupRects: function () {
            var oEditor = this;
            var oRects = this._computeRects();
            this._graphModel.nodes.forEach(function (oNode) {
                if (!oEditor._isGroup(oNode) || !oRects[oNode.alias]) {
                    return;
                }
                var oRect = oRects[oNode.alias];
                var oNew = { x: Math.round(oRect.x), y: Math.round(oRect.y), width: Math.round(oRect.width), height: Math.round(oRect.height) };
                var oDiagram = isPlainObject(oNode.diagram) ? oNode.diagram : {};
                if (['x', 'y', 'width', 'height'].some(function (sKey) { return oDiagram[sKey] !== oNew[sKey]; })) {
                    oNode.diagram = Object.assign({}, oDiagram, oNew);
                }
            });
        },
        _setHistoryBaseline: function () {
            this._history = [JSON.stringify(this._graphModel)];
            this._historyIdx = 0;
            this._savedJson = JSON.stringify(this.getData());
        },

        /**
         * Records the current model in the undo history and re-renders the editor
         * 
         * @param {object[]} [aSelection] - selection to restore after rendering
         */
        _commit: function (aSelection) {
            this._persistGroupRects();
            var sJson = JSON.stringify(this._graphModel);
            if (this._history[this._historyIdx] !== sJson) {
                this._history = this._history.slice(0, this._historyIdx + 1);
                this._history.push(sJson);
                if (this._history.length > HISTORY_MAX) {
                    this._history.shift();
                }
                this._historyIdx = this._history.length - 1;
            }
            this._render(aSelection === undefined ? this._selection : aSelection);
            this._changed();
        },

        _restoreHistory: function (iIdx) {
            var oEditor = this;
            this._historyIdx = iIdx;
            this._graphModel = JSON.parse(this._history[iIdx]);
            var aSelection = this._selection.filter(function (oSel) { return oEditor._getItem(oSel.kind, oSel.key) !== null; });
            this._render(aSelection);
            this._changed();
        },

        _changed: function () {
            this._updateToolbar();
            this._renderDetails();
            this._renderStatus();
            if (typeof this._opts.onChange === 'function') {
                this._opts.onChange(this);
            }
        },

        // ==================== Server calls ====================

        _call: function (sRoute, oPayload, bBusy) {
            var oEditor = this;
            if (typeof this._opts.api !== 'function') {
                return Promise.reject(new Error('No API configured for the NodeEditor!'));
            }
            var fnBusy = function (bOn) {
                if (bBusy && typeof oEditor._opts.onBusy === 'function') {
                    oEditor._opts.onBusy(bOn, sRoute);
                }
            };
            fnBusy(true);
            return Promise.resolve()
                .then(function () { return oEditor._opts.api(sRoute, oPayload); })
                .then(function (oResult) {
                    fnBusy(false);
                    return oResult;
                }, function (oError) {
                    fnBusy(false);
                    oEditor._handleError(oError);
                    throw oError;
                });
        },

        /**
         * Removes the `effects` (objects changed on the server while saving) from a response and passes them to `onEffects`
         * 
         * The effects are not part of the graph and must not be sent back to the server with it.
         * 
         * @param {object} oResponse
         * @private
         */
        _takeEffects: function (oResponse) {
            if (! oResponse || ! Array.isArray(oResponse.effects)) {
                return;
            }
            var aEffects = oResponse.effects;
            delete oResponse.effects;
            if (aEffects.length > 0 && typeof this._opts.onEffects === 'function') {
                try {
                    this._opts.onEffects(aEffects);
                } catch (oError) {
                    console.error('Could not apply NodeEditor effects', oError);
                }
            }
        },

        _handleError: function (oError) {
            this._status('');
            if (typeof this._opts.onError === 'function') {
                this._opts.onError(oError);
            } else {
                console.error(oError);
                window.alert(oError && oError.message ? oError.message : String(oError));
            }
        },

        // ==================== DOM ====================

        _buildDom: function () {
            var oEditor = this;
            var oT = this._t;
            var domRoot = document.createElement('div');
            domRoot.className = 'exf-nodeeditor' + (this.isReadOnly() ? ' exf-ne-readonly' : '');
            domRoot.tabIndex = 0;
            domRoot.innerHTML = ''
                + '<div class="exf-ne-toolbar" role="toolbar"></div>'
                + '<div class="exf-ne-body">'
                +   '<div class="exf-ne-library"><div class="exf-ne-panel-title">' + escapeHtml(oT.LIBRARY) + '</div>'
                +     '<div class="exf-ne-library-hint">' + escapeHtml(oT.LIBRARY_HINT) + '</div><div class="exf-ne-library-groups"></div></div>'
                +   '<div class="exf-ne-canvas">'
                +     '<div class="exf-ne-graph"></div>'
                +     '<div class="exf-ne-empty" hidden><strong>' + escapeHtml(oT.EMPTY_CANVAS) + '</strong><span>' + escapeHtml(oT.EMPTY_CANVAS_HINT) + '</span></div>'
                +     '<div class="exf-ne-minimap"></div>'
                +   '</div>'
                +   '<div class="exf-ne-sidebar"><div class="exf-ne-panel-title">' + escapeHtml(oT.DETAILS) + '</div><div class="exf-ne-details"></div>'
                +     '<div class="exf-ne-help">' + escapeHtml(oT.HELP) + '</div></div>'
                + '</div>'
                + '<div class="exf-ne-statusbar"><span class="exf-ne-status"></span><span class="exf-ne-stats"></span></div>';
            this._host.innerHTML = '';
            this._host.appendChild(domRoot);
            this._dom = {
                root: domRoot,
                toolbar: domRoot.querySelector('.exf-ne-toolbar'),
                library: domRoot.querySelector('.exf-ne-library-groups'),
                canvas: domRoot.querySelector('.exf-ne-canvas'),
                graph: domRoot.querySelector('.exf-ne-graph'),
                empty: domRoot.querySelector('.exf-ne-empty'),
                minimap: domRoot.querySelector('.exf-ne-minimap'),
                details: domRoot.querySelector('.exf-ne-details'),
                status: domRoot.querySelector('.exf-ne-status'),
                stats: domRoot.querySelector('.exf-ne-stats')
            };
            // Drop templates from the library onto the canvas
            this._dom.canvas.addEventListener('dragover', function (oEvent) {
                if (oEditor._draggedTemplate) {
                    oEvent.preventDefault();
                    oEvent.dataTransfer.dropEffect = 'copy';
                    oEditor._showDropPreview(oEditor._draggedTemplate, oEvent.clientX, oEvent.clientY);
                }
            });
            this._dom.canvas.addEventListener('dragleave', function (oEvent) {
                // dragleave also fires when moving over child elements - hide only if the pointer left the canvas
                if (!oEvent.relatedTarget || !oEditor._dom.canvas.contains(oEvent.relatedTarget)) {
                    oEditor._hideDropPreview();
                }
            });
            this._dom.canvas.addEventListener('drop', function (oEvent) {
                oEditor._hideDropPreview();
                if (!oEditor._draggedTemplate) {
                    return;
                }
                oEvent.preventDefault();
                var oTemplate = oEditor._draggedTemplate;
                oEditor._draggedTemplate = null;
                oEditor.addNode(oTemplate, oEditor._x6.clientToLocal(oEvent.clientX, oEvent.clientY)).catch(function () {});
            });
        },

        /**
         * Returns the size a node created from the template will have on the canvas
         * 
         * @param {object} oTemplate
         * @return {{width: number, height: number}}
         */
        _getTemplateSize: function (oTemplate) {
            var oDiagram = isPlainObject(oTemplate.diagram) ? oTemplate.diagram : {};
            return {
                width: oDiagram.width || NODE_WIDTH,
                height: oDiagram.height || NODE_HEIGHT
            };
        },

        /**
         * Shows a frame at the position and in the size, where a dragged template would be placed when dropped
         * 
         * @param {object} oTemplate
         * @param {number} iClientX
         * @param {number} iClientY
         */
        _showDropPreview: function (oTemplate, iClientX, iClientY) {
            var oSize = this._getTemplateSize(oTemplate);
            var oPoint = this._x6.clientToLocal(iClientX, iClientY);
            // Same position as in addNode() - snapped to the grid
            var fLocalX = snap(oPoint.x - oSize.width / 2);
            var fLocalY = snap(oPoint.y - oSize.height / 2);
            var oTopLeft = this._x6.localToClient(fLocalX, fLocalY);
            this._setDropTarget(this._findGroupAt({ x: fLocalX, y: fLocalY, width: oSize.width, height: oSize.height }, null));
            var oCanvasRect = this._dom.canvas.getBoundingClientRect();
            var fZoom = this._x6.zoom();
            var domPreview = this._dom.dropPreview;
            if (!domPreview) {
                domPreview = document.createElement('div');
                domPreview.className = 'exf-ne-drop-preview';
                this._dom.canvas.appendChild(domPreview);
                this._dom.dropPreview = domPreview;
            }
            domPreview.style.color = oTemplate.color || COLOR_DEFAULT;
            domPreview.style.left = (oTopLeft.x - oCanvasRect.left) + 'px';
            domPreview.style.top = (oTopLeft.y - oCanvasRect.top) + 'px';
            domPreview.style.width = (oSize.width * fZoom) + 'px';
            domPreview.style.height = (oSize.height * fZoom) + 'px';
            domPreview.hidden = false;
        },

        _hideDropPreview: function () {
            this._setDropTarget(null);
            if (this._dom && this._dom.dropPreview) {
                this._dom.dropPreview.hidden = true;
            }
        },

        _on: function (domTarget, sEvent, fnHandler, oOptions) {
            domTarget.addEventListener(sEvent, fnHandler, oOptions);
            this._listeners.push([domTarget, sEvent, fnHandler, oOptions]);
        },

        _status: function (sText) {
            this._statusText = sText || '';
            this._renderStatus();
        },

        _renderStatus: function () {
            if (!this._dom) {
                return;
            }
            var bDirty = !this.isReadOnly() && this.isDirty();
            var sText = this._statusText || '';
            if (this.isReadOnly()) {
                sText = this._t.READ_ONLY + (sText ? ' - ' + sText : '');
            } else if (bDirty) {
                // One-time messages like "Saved" are not relevant anymore once the graph changes
                this._statusText = '';
                sText = this._t.UNSAVED_CHANGES;
            }
            if (this._routingWarning) {
                sText += (sText ? ' | ' : '') + this._t.ROUTING_WARNING;
            }
            this._dom.status.textContent = sText;
            this._dom.status.classList.toggle('exf-ne-status-dirty', bDirty);
            this._dom.stats.textContent = this._t.NODES + ': ' + this._graphModel.nodes.length + '   ' + this._t.EDGES + ': ' + this._graphModel.edges.length;
        },

        // ==================== Toolbar ====================

        _getCommands: function () {
            var oEditor = this;
            var oT = this._t;
            var bRO = this.isReadOnly();
            var fnIgnore = function () {};
            return {
                undo: { icon: 'undo', title: oT.UNDO, hidden: bRO, enabled: function () { return oEditor._historyIdx > 0; }, run: function () { oEditor.undo(); } },
                redo: { icon: 'repeat', title: oT.REDO, hidden: bRO, enabled: function () { return oEditor._historyIdx < oEditor._history.length - 1; }, run: function () { oEditor.redo(); } },
                save: { icon: 'floppy-o', title: oT.SAVE, hidden: bRO, cls: 'exf-ne-btn-save', active: function () { return oEditor.isDirty(); }, run: function () { oEditor.save().catch(fnIgnore); } },
                reset: { icon: 'refresh', title: oT.RESET, hidden: bRO, run: function () { oEditor._confirmReset(); } },
                editGraph: { icon: 'cog', title: oT.EDIT_GRAPH, hidden: bRO || oEditor._opts.canEdit.graph === false, run: function () { oEditor.edit('graph'); } },
                edit: { icon: 'pencil', title: oT.EDIT, hidden: bRO, enabled: function () { var o = oEditor._getSingleSelection(); return o !== null && oEditor._canEdit(o.kind, o.key); }, run: function () { oEditor.editSelected(); } },
                clone: { icon: 'clone', title: oT.CLONE, hidden: bRO, enabled: function () { return oEditor._allows('add_nodes') && oEditor._getSingleSelection('node') !== null; }, run: function () { oEditor.cloneSelected().catch(fnIgnore); } },
                'delete': { icon: 'trash', title: oT.DELETE, hidden: bRO, enabled: function () { return oEditor._selection.some(function (o) { return oEditor._allows(o.kind === 'node' ? 'delete_nodes' : 'delete_edges'); }); }, run: function () { oEditor.deleteSelected(); } },
                template: { icon: 'bookmark-o', title: oT.SAVE_AS_TEMPLATE, hidden: bRO, enabled: function () { return oEditor._allows('add_nodes') && oEditor._getSingleSelection('node') !== null; }, run: function () { oEditor.saveSelectedAsTemplate().catch(fnIgnore); } },
                layout: { icon: 'sitemap', title: oT.AUTO_LAYOUT, hidden: bRO, menu: [
                    { title: oT.LAYOUT_LR, run: function () { oEditor.autoLayout('LR'); } },
                    { title: oT.LAYOUT_TB, run: function () { oEditor.autoLayout('TB'); } }
                ] },
                resetRoutes: { icon: 'random', title: oT.RESET_ROUTES, hidden: bRO, run: function () { oEditor.resetRoutes(); } },
                align: { icon: 'align-left', title: oT.ALIGN, hidden: bRO, enabled: function () { return oEditor._selection.filter(function (o) { return o.kind === 'node'; }).length > 1; }, menu: [
                    { title: oT.ALIGN_LEFT, run: function () { oEditor.align('left'); } },
                    { title: oT.ALIGN_CENTER, run: function () { oEditor.align('center'); } },
                    { title: oT.ALIGN_RIGHT, run: function () { oEditor.align('right'); } },
                    { title: oT.ALIGN_TOP, run: function () { oEditor.align('top'); } },
                    { title: oT.ALIGN_MIDDLE, run: function () { oEditor.align('middle'); } },
                    { title: oT.ALIGN_BOTTOM, run: function () { oEditor.align('bottom'); } }
                ] },
                copyGraph: { icon: function () { return oEditor._copied ? 'check' : 'files-o'; }, title: function () { return oEditor._copied ? oT.COPIED : oT.COPY_GRAPH; }, run: function () { oEditor.copyToClipboard().catch(fnIgnore); } },
                pasteGraph: { icon: 'clipboard', title: oT.PASTE_GRAPH, hidden: bRO, enabled: function () { return oEditor._allows('add_nodes') && oEditor._allows('delete_nodes'); }, run: function () { oEditor.pasteGraph().catch(fnIgnore); } },
                'export': { icon: 'download', title: oT.EXPORT, menu: [
                    { title: oT.EXPORT_PNG, run: function () { oEditor.exportPng(); } },
                    { title: oT.EXPORT_JSON, run: function () { oEditor.exportJson(); } }
                ] },
                zoomOut: { icon: 'search-minus', title: oT.ZOOM_OUT, run: function () { oEditor.zoom(-0.1); } },
                zoomLabel: { label: function () { return oEditor._x6 ? Math.round(oEditor._x6.zoom() * 100) + '%' : ''; } },
                zoomIn: { icon: 'search-plus', title: oT.ZOOM_IN, run: function () { oEditor.zoom(0.1); } },
                fit: { icon: 'arrows-alt', title: oT.FIT, run: function () { oEditor.fit(); } },
                maximize: { icon: function () { return oEditor._maximized ? 'compress' : 'expand'; }, title: function () { return oEditor._maximized ? oT.RESTORE : oT.MAXIMIZE; }, run: function () { oEditor.toggleMaximize(); } }
            };
        },

        /**
         * Returns the toolbar structure: an array of button groups. Groups are arrays of command names or
         * objects like `{align: "right", items: [...]}`. Can be overridden via `toolbar` option.
         */
        _getToolbarLayout: function () {
            return this._opts.toolbar || [
                ['undo', 'redo', 'save', 'reset'],
                ['editGraph', 'edit', 'clone', 'delete', 'template'],
                ['layout', 'resetRoutes', 'align'],
                ['copyGraph', 'pasteGraph'],
                { align: 'right', items: ['export', 'zoomOut', 'zoomLabel', 'zoomIn', 'fit', 'maximize'] }
            ];
        },

        _buildToolbar: function () {
            var oEditor = this;
            var oCommands = this._getCommands();
            var domToolbar = this._dom.toolbar;
            this._commands = oCommands;
            this._toolbarButtons = {};
            domToolbar.innerHTML = '';
            this._getToolbarLayout().forEach(function (mGroup) {
                var aItems = Array.isArray(mGroup) ? mGroup : mGroup.items;
                var domGroup = document.createElement('div');
                domGroup.className = 'exf-ne-btn-group' + (mGroup.align === 'right' ? ' exf-ne-btn-group-right' : '');
                aItems.forEach(function (sName) {
                    var oCmd = oCommands[sName];
                    var domItem;
                    if (!oCmd || oCmd.hidden) {
                        return;
                    }
                    if (oCmd.label) {
                        domItem = document.createElement('span');
                        domItem.className = 'exf-ne-toolbar-label';
                    } else {
                        domItem = document.createElement('button');
                        domItem.type = 'button';
                        domItem.className = 'exf-ne-btn' + (oCmd.cls ? ' ' + oCmd.cls : '') + (oCmd.menu ? ' exf-ne-btn-menu' : '');
                        domItem.addEventListener('click', function (oEvent) {
                            oEvent.stopPropagation();
                            if (domItem.disabled) {
                                return;
                            }
                            if (oCmd.menu) {
                                oEditor._openMenu(oCmd.menu, domItem);
                            } else {
                                oEditor._dom.root.focus({ preventScroll: true });
                                oCmd.run();
                            }
                        });
                    }
                    oEditor._toolbarButtons[sName] = domItem;
                    domGroup.appendChild(domItem);
                });
                if (domGroup.children.length > 0) {
                    domToolbar.appendChild(domGroup);
                }
            });
            this._updateToolbar();
        },

        _updateToolbar: function () {
            var oEditor = this;
            if (!this._toolbarButtons) {
                return;
            }
            Object.keys(this._toolbarButtons).forEach(function (sName) {
                var oCmd = oEditor._commands[sName];
                var domItem = oEditor._toolbarButtons[sName];
                if (oCmd.label) {
                    domItem.textContent = oCmd.label();
                    return;
                }
                var sIcon = typeof oCmd.icon === 'function' ? oCmd.icon() : oCmd.icon;
                var sTitle = typeof oCmd.title === 'function' ? oCmd.title() : oCmd.title;
                domItem.innerHTML = '<i class="' + escapeHtml(oEditor._opts.iconClass(sIcon)) + '"></i>' + (oCmd.menu ? '<i class="exf-ne-caret"></i>' : '');
                domItem.title = sTitle;
                domItem.setAttribute('aria-label', sTitle);
                domItem.disabled = oCmd.enabled ? !oCmd.enabled() : false;
                domItem.classList.toggle('exf-ne-btn-active', oCmd.active ? oCmd.active() : false);
            });
        },

        _openMenu: function (aItems, domAnchor, oPoint) {
            var oEditor = this;
            this._closeContextMenu();
            var domMenu = document.createElement('div');
            domMenu.className = 'exf-ne-menu';
            aItems.forEach(function (oItem) {
                if (oItem.hidden) {
                    return;
                }
                if (oItem.header) {
                    var domHeader = document.createElement('div');
                    domHeader.className = 'exf-ne-menu-header';
                    domHeader.textContent = oItem.title;
                    domMenu.appendChild(domHeader);
                    return;
                }
                var domBtn = document.createElement('button');
                domBtn.type = 'button';
                domBtn.textContent = oItem.title;
                domBtn.disabled = !!oItem.disabled;
                if (oItem.danger) {
                    domBtn.className = 'exf-ne-danger';
                }
                domBtn.addEventListener('click', function (oEvent) {
                    oEvent.stopPropagation();
                    oEditor._closeContextMenu();
                    oEditor._dom.root.focus({ preventScroll: true });
                    oItem.run();
                });
                domMenu.appendChild(domBtn);
            });
            document.body.appendChild(domMenu);
            var oRect = domAnchor ? domAnchor.getBoundingClientRect() : null;
            var iLeft = oPoint ? oPoint.x : oRect.left;
            var iTop = oPoint ? oPoint.y : oRect.bottom + 2;
            // Keep the menu inside the window
            var oMenuRect = domMenu.getBoundingClientRect();
            if (iLeft + oMenuRect.width > window.innerWidth) {
                iLeft = Math.max(0, (oRect ? oRect.right : iLeft) - oMenuRect.width);
            }
            if (iTop + oMenuRect.height > window.innerHeight) {
                iTop = Math.max(0, iTop - oMenuRect.height);
            }
            domMenu.style.left = iLeft + 'px';
            domMenu.style.top = iTop + 'px';
            this._menu = domMenu;
            this._menuCloser = function (oEvent) {
                if (!domMenu.contains(oEvent.target)) {
                    oEditor._closeContextMenu();
                }
            };
            setTimeout(function () {
                if (oEditor._menuCloser) {
                    document.addEventListener('mousedown', oEditor._menuCloser, true);
                }
            }, 0);
        },

        _closeContextMenu: function () {
            if (this._menu) {
                this._menu.remove();
                this._menu = null;
            }
            if (this._menuCloser) {
                document.removeEventListener('mousedown', this._menuCloser, true);
                this._menuCloser = null;
            }
        },

        _openContextMenu: function (oSel, oEvent) {
            var oEditor = this;
            var oT = this._t;
            var fnIgnore = function () {};
            if (this.isReadOnly()) {
                return;
            }
            this._openMenu([
                { title: oT.EDIT, hidden: !this._canEdit(oSel.kind, oSel.key), run: function () { oEditor.edit(oSel.kind, oSel.key); } },
                { title: oT.CLONE, hidden: oSel.kind !== 'node' || !this._allows('add_nodes'), run: function () { oEditor.cloneSelected().catch(fnIgnore); } },
                { title: oT.SAVE_AS_TEMPLATE, hidden: oSel.kind !== 'node' || !this._allows('add_nodes'), run: function () { oEditor.saveSelectedAsTemplate().catch(fnIgnore); } },
                { title: oT.RESET_ROUTES, hidden: oSel.kind !== 'edge', run: function () { oEditor.resetRoutes(); } },
                { title: oT.DELETE, danger: true, hidden: !this._allows(oSel.kind === 'node' ? 'delete_nodes' : 'delete_edges'), run: function () { oEditor.deleteSelected(); } }
            ], null, { x: oEvent.clientX, y: oEvent.clientY });
        },

        /**
         * Opens the context menu of a port: currently allows to move it to another side of its node
         * 
         * @param {string} sNodeAlias
         * @param {string} sPortAlias
         * @param {MouseEvent} oEvent
         */
        _openPortContextMenu: function (sNodeAlias, sPortAlias, oEvent) {
            var oEditor = this;
            var oT = this._t;
            var oNode = this._findNode(sNodeAlias);
            var oPort = oNode ? findConnector(oNode, sPortAlias) : null;
            if (!oPort || this.isReadOnly() || this._isNodeBusy(sNodeAlias)) {
                return;
            }
            var sCurrent = portSide(oPort);
            var oTitles = { left: oT.PORT_LEFT, right: oT.PORT_RIGHT, top: oT.PORT_TOP, bottom: oT.PORT_BOTTOM };
            var aItems = [{ header: true, title: oT.PORT_POSITION }];
            SIDES.forEach(function (sSide) {
                aItems.push({
                    title: oTitles[sSide],
                    disabled: sSide === sCurrent,
                    run: function () { oEditor.movePort(sNodeAlias, sPortAlias, sSide).catch(function () {}); }
                });
            });
            this._openMenu(aItems, null, { x: oEvent.clientX, y: oEvent.clientY });
        },

        /**
         * Moves a port or gate of a node to another side of the node (`left`, `right`, `top` or `bottom`)
         * 
         * The changed node is passed through the server like every other node change, so the
         * prototype can validate it and update its attributes.
         * 
         * @param {string} sNodeAlias
         * @param {string} sPortAlias
         * @param {string} sSide
         * @return {Promise}
         */
        movePort: function (sNodeAlias, sPortAlias, sSide) {
            var oEditor = this;
            var oNode = this._findNode(sNodeAlias);
            if (!oNode || this.isReadOnly() || SIDES.indexOf(sSide) === -1) {
                return Promise.resolve(null);
            }
            var oChanged = clone(oNode);
            // Simple nodes have `ports`, groups have `gates`
            var sListKey = this._findGate(oNode, sPortAlias) ? 'gates' : 'ports';
            var oPort = (oChanged[sListKey] || []).find(function (oP) { return oP.alias === sPortAlias; });
            if (!oPort || portSide(oPort) === sSide) {
                return Promise.resolve(null);
            }
            oPort.position = sSide;
            // The stored configuration of the node wins over its properties on the server - update it too
            var oAttrs = isPlainObject(oChanged.attributes) ? oChanged.attributes : null;
            if (oAttrs && oAttrs.CONFIG_UXON !== undefined && oAttrs.CONFIG_UXON !== null && oAttrs.CONFIG_UXON !== '') {
                var bString = typeof oAttrs.CONFIG_UXON === 'string';
                var oConfig;
                try {
                    oConfig = bString ? JSON.parse(oAttrs.CONFIG_UXON) : clone(oAttrs.CONFIG_UXON);
                } catch (e) {
                    oConfig = null;
                }
                if (isPlainObject(oConfig)) {
                    oConfig[sListKey] = clone(oChanged[sListKey]);
                    oAttrs.CONFIG_UXON = bString ? JSON.stringify(oConfig) : oConfig;
                }
            }
            this._setNodeBusy(sNodeAlias, true);
            return this._call('node/render', { data: this.getData(), node: oChanged })
                .then(function (oRendered) {
                    oEditor._setNodeBusy(sNodeAlias, false);
                    oEditor._replaceNode(sNodeAlias, oRendered);
                    oEditor._commit([{ kind: 'node', key: oRendered.alias }]);
                    return oRendered;
                }, function (oError) {
                    oEditor._setNodeBusy(sNodeAlias, false);
                    throw oError;
                });
        },

        _confirmReset: function () {
            var oEditor = this;
            var oPromise = this.isDirty() ? this._confirm(this._t.CONFIRM_RESET) : Promise.resolve(true);
            oPromise.then(function (bOk) {
                if (bOk) {
                    oEditor.reload().catch(function () {});
                }
            });
        },

        _confirm: function (sText) {
            if (typeof this._opts.confirm === 'function') {
                return Promise.resolve(this._opts.confirm(sText));
            }
            return Promise.resolve(window.confirm(sText));
        },

        // ==================== Keyboard ====================

        _bindKeyboard: function () {
            var oEditor = this;
            this._on(this._dom.root, 'keydown', function (oEvent) {
                var domTarget = oEvent.target;
                var sTag = (domTarget && domTarget.tagName) || '';
                if (sTag === 'INPUT' || sTag === 'TEXTAREA' || sTag === 'SELECT' || (domTarget && domTarget.isContentEditable)) {
                    return;
                }
                var bCtrl = oEvent.ctrlKey || oEvent.metaKey;
                var sKey = (oEvent.key || '').length === 1 ? oEvent.key.toLowerCase() : oEvent.key;
                var bHandled = true;
                switch (true) {
                    case sKey === 'Escape':
                        if (oEditor._menu) {
                            oEditor._closeContextMenu();
                        } else if (oEditor._maximized) {
                            oEditor.toggleMaximize(false);
                        } else {
                            oEditor._x6Selection.clean();
                        }
                        break;
                    case oEditor.isReadOnly():
                        bHandled = false;
                        break;
                    case bCtrl && sKey === 'z' && !oEvent.shiftKey:
                        oEditor.undo();
                        break;
                    case bCtrl && (sKey === 'y' || (sKey === 'z' && oEvent.shiftKey)):
                        oEditor.redo();
                        break;
                    case bCtrl && sKey === 's':
                        oEditor.save().catch(function () {});
                        break;
                    case sKey === 'Delete' || sKey === 'Backspace':
                        oEditor.deleteSelected();
                        break;
                    case sKey === 'F2' || sKey === 'Enter':
                        oEditor.editSelected();
                        break;
                    default:
                        bHandled = false;
                }
                if (bHandled) {
                    oEvent.preventDefault();
                    oEvent.stopPropagation();
                }
            });
        },

        // ==================== Library ====================

        _renderLibrary: function () {
            var oEditor = this;
            var domLib = this._dom.library;
            var aGroups = this._library.filter(function (oGroup) { return (oGroup.nodes || []).length > 0; });
            domLib.innerHTML = '';
            if (aGroups.length === 0) {
                domLib.innerHTML = '<div class="exf-ne-muted">' + escapeHtml(this._t.LIBRARY_EMPTY) + '</div>';
                return;
            }
            aGroups.forEach(function (oGroup) {
                var domGroup = document.createElement('div');
                domGroup.className = 'exf-ne-library-group' + (oGroup.user_defined ? ' exf-ne-library-user' : '');
                domGroup.innerHTML = '<div class="exf-ne-library-group-title">' + escapeHtml(oGroup.group_name) + '</div>';
                oGroup.nodes.forEach(function (oTemplate) {
                    var domItem = document.createElement('button');
                    var sColor = oTemplate.color || COLOR_DEFAULT;
                    domItem.type = 'button';
                    domItem.className = 'exf-ne-library-item';
                    domItem.draggable = true;
                    domItem.innerHTML = '<span class="exf-ne-library-icon" style="color:' + escapeHtml(sColor) + '">' + iconHtml(oTemplate.icon || 'square-o', oTemplate.icon_set, oEditor._opts.iconClass) + '</span>'
                        + '<span class="exf-ne-library-text"><span>' + escapeHtml(oTemplate.name || shortClassName(oTemplate['class'])) + '</span>'
                        + (oTemplate.description ? '<small>' + escapeHtml(oTemplate.description) + '</small>' : '') + '</span>';
                    domItem.title = oTemplate.description || oTemplate.name || '';
                    domItem.addEventListener('dragstart', function (oEvent) {
                        oEditor._draggedTemplate = oTemplate;
                        oEvent.dataTransfer.effectAllowed = 'copy';
                        oEvent.dataTransfer.setData('text/plain', oTemplate.name || 'node');
                    });
                    domItem.addEventListener('dragend', function () {
                        oEditor._hideDropPreview();
                        setTimeout(function () { oEditor._draggedTemplate = null; }, 0);
                    });
                    domItem.addEventListener('click', function () {
                        oEditor.addNode(oTemplate).catch(function () {});
                    });
                    domGroup.appendChild(domItem);
                });
                domLib.appendChild(domGroup);
            });
        },

        // ==================== Details sidebar ====================

        _renderDetails: function () {
            var oEditor = this;
            var oT = this._t;
            var aSel = this._selection;
            var sHtml = '';
            var row = function (sLabel, sValue) {
                if (sValue === null || sValue === undefined || sValue === '') {
                    return '';
                }
                return '<div class="exf-ne-prop"><label>' + escapeHtml(sLabel) + '</label><div>' + escapeHtml(sValue) + '</div></div>';
            };
            if (!this._dom) {
                return;
            }
            if (aSel.length > 1) {
                sHtml = '<div class="exf-ne-muted">' + escapeHtml(oT.MULTIPLE_SELECTED.replace('%n%', aSel.length)) + '</div>';
            } else if (aSel.length === 1 && aSel[0].kind === 'node') {
                var oNode = this._findNode(aSel[0].key);
                if (oNode) {
                    var oParent = oNode.group_parent_alias ? this._findNode(oNode.group_parent_alias) : null;
                    sHtml += '<div class="exf-ne-details-title">' + escapeHtml(oNode.name) + '</div>';
                    sHtml += row(oT.TYPE, oNode.type_caption || oNode.type_name || shortClassName(oNode['class']));
                    sHtml += row(oT.ALIAS, oNode.alias);
                    sHtml += row(oT.DESCRIPTION, oNode.description);
                    sHtml += row(oT.GROUP, oParent ? oParent.name : null);
                    [['ports', oT.PORTS], ['gates', oT.GATES]].forEach(function (aList) {
                        var aConns = oNode[aList[0]] || [];
                        if (aConns.length === 0) {
                            return;
                        }
                        sHtml += '<div class="exf-ne-prop"><label>' + escapeHtml(aList[1]) + '</label><ul class="exf-ne-ports">';
                        aConns.forEach(function (oPort) {
                            sHtml += '<li><span class="exf-ne-port-dir exf-ne-port-' + escapeHtml(oPort.direction) + '">'
                                + escapeHtml(oPort.direction === 'out' ? oT.PORT_OUT : oT.PORT_IN) + '</span> '
                                + escapeHtml(oPort.name || oPort.alias) + (oPort.description ? ' <small>' + escapeHtml(oPort.description) + '</small>' : '') + '</li>';
                        });
                        sHtml += '</ul></div>';
                    });
                    if ((oNode.implications || []).length > 0) {
                        sHtml += '<div class="exf-ne-prop"><label>' + escapeHtml(oT.IMPLICATIONS) + '</label><ul class="exf-ne-ports">';
                        oNode.implications.forEach(function (oImpl) {
                            sHtml += '<li>' + (oImpl.icon && !isSvgIcon(oImpl.icon, oImpl.icon_set) ? '<i class="' + escapeHtml(oEditor._opts.iconClass(oImpl.icon, oImpl.icon_set)) + '"></i> ' : '')
                                + escapeHtml(oImpl.name || oImpl.alias) + (oImpl.description ? ' <small>' + escapeHtml(oImpl.description) + '</small>' : '') + '</li>';
                        });
                        sHtml += '</ul></div>';
                    }
                }
            } else if (aSel.length === 1 && aSel[0].kind === 'edge') {
                var oEdge = this._findEdge(aSel[0].key);
                if (oEdge) {
                    var oFrom = this._findNode(oEdge.from_node_alias);
                    var oTo = this._findNode(oEdge.to_node_alias);
                    var sFromName = oFrom ? (oFrom.name || oFrom.alias) : oEdge.from_node_alias;
                    var sToName = oTo ? (oTo.name || oTo.alias) : oEdge.to_node_alias;
                    sHtml += '<div class="exf-ne-details-title">' + escapeHtml(oEdge.name || (sFromName + ' \u2192 ' + sToName)) + '</div>';
                    sHtml += row(oT.TYPE, shortClassName(oEdge['class']));
                    sHtml += row(oT.FROM, sFromName + ' : ' + oEdge.from_port_alias);
                    sHtml += row(oT.TO, sToName + ' : ' + oEdge.to_port_alias);
                    sHtml += row(oT.ACTION, oEdge.action_alias);
                    sHtml += row(oT.DESCRIPTION, oEdge.description);
                }
            } else {
                var oGraph = this._graphModel;
                var oAttrs = oGraph.attributes || {};
                sHtml += '<div class="exf-ne-details-title">' + escapeHtml(oGraph.name || '') + '</div>';
                sHtml += row(oT.TYPE, shortClassName(oGraph['class']));
                sHtml += row(oT.ALIAS, oAttrs.ALIAS_WITH_NS || oAttrs.ALIAS);
                sHtml += row(oT.VERSION, oAttrs.VERSION);
                sHtml += row(oT.DESCRIPTION, oGraph.description);
            }
            var oSingle = this._getSingleSelection();
            var sKind = oSingle ? oSingle.kind : (aSel.length === 0 ? 'graph' : null);
            if (sKind && this._canEdit(sKind, oSingle ? oSingle.key : null)) {
                sHtml += '<div class="exf-ne-details-actions"><button type="button" class="exf-ne-btn exf-ne-btn-text" data-action="edit">'
                    + '<i class="' + escapeHtml(this._opts.iconClass(sKind === 'graph' ? 'cog' : 'pencil')) + '"></i> '
                    + escapeHtml(sKind === 'graph' ? oT.EDIT_GRAPH : oT.EDIT) + '</button></div>';
            }
            this._dom.details.innerHTML = sHtml;
            var domEdit = this._dom.details.querySelector('[data-action="edit"]');
            if (domEdit) {
                domEdit.addEventListener('click', function () { oEditor.editSelected(); });
            }
        },

        _getSingleSelection: function (sKind) {
            if (this._selection.length !== 1) {
                return null;
            }
            var oSel = this._selection[0];
            return (!sKind || oSel.kind === sKind) ? oSel : null;
        },

        // ==================== Built-in editor and prompts ====================

        /**
         * Simple fallback editor for facades without editor dialogs: name, alias, description and JSON configuration
         */
        _openBuiltInEditor: function (sKind, oItem) {
            var oEditor = this;
            var oT = this._t;
            var oAttrs = isPlainObject(oItem.attributes) ? oItem.attributes : {};
            var mConfig = oAttrs.CONFIG_UXON;
            var sConfig = '';
            if (mConfig !== null && mConfig !== undefined && mConfig !== '') {
                try {
                    sConfig = JSON.stringify(typeof mConfig === 'string' ? JSON.parse(mConfig) : mConfig, null, 4);
                } catch (e) {
                    sConfig = String(mConfig);
                }
            }
            var aFields = [{ name: 'NAME', label: oT.NAME, value: oAttrs.NAME !== undefined ? (oAttrs.NAME || '') : (oItem.name || '') }];
            if (sKind !== 'edge') {
                aFields.push({ name: 'ALIAS', label: oT.ALIAS, value: oAttrs.ALIAS !== undefined ? (oAttrs.ALIAS || '') : (oItem.alias || '') });
            }
            aFields.push({ name: 'DESCRIPTION', label: oT.DESCRIPTION, value: oAttrs.DESCRIPTION !== undefined ? (oAttrs.DESCRIPTION || '') : (oItem.description || ''), multiline: true, rows: 3 });
            aFields.push({ name: 'CONFIG_UXON', label: oT.CONFIGURATION, value: sConfig, multiline: true, rows: 14, code: true, validate: function (sVal) {
                if (sVal.trim() === '') {
                    return null;
                }
                try {
                    JSON.parse(sVal);
                    return null;
                } catch (e) {
                    return oT.INVALID_JSON + ': ' + e.message;
                }
            } });
            this._modal(oItem.name || oT.EDIT, aFields).then(function (oValues) {
                if (!oValues) {
                    return;
                }
                oValues.CONFIG_UXON = oValues.CONFIG_UXON.trim() === '' ? null : oValues.CONFIG_UXON;
                oEditor.applyEditorData({ rows: [oValues] }).catch(function () {});
            });
        },

        _prompt: function (sTitle, sLabel, sDefault) {
            return this._modal(sTitle, [{ name: 'value', label: sLabel, value: sDefault || '' }])
                .then(function (oValues) { return oValues ? oValues.value.trim() : null; });
        },

        /**
         * Shows a small modal form inside the editor and resolves with the values or NULL if cancelled
         */
        _modal: function (sTitle, aFields) {
            var oEditor = this;
            var oT = this._t;
            return new Promise(function (fnResolve) {
                var domOverlay = document.createElement('div');
                var sHtml = '<form class="exf-ne-modal" role="dialog" aria-modal="true"><div class="exf-ne-modal-title">' + escapeHtml(sTitle) + '</div><div class="exf-ne-modal-body">';
                domOverlay.className = 'exf-ne-modal-overlay';
                aFields.forEach(function (oField, iIdx) {
                    var sId = 'exf-ne-field-' + iIdx;
                    sHtml += '<label for="' + sId + '">' + escapeHtml(oField.label) + '</label>';
                    if (oField.multiline) {
                        sHtml += '<textarea id="' + sId + '" name="' + escapeHtml(oField.name) + '" rows="' + (oField.rows || 3) + '"' + (oField.code ? ' class="exf-ne-code" spellcheck="false"' : '') + '>' + escapeHtml(oField.value) + '</textarea>';
                    } else {
                        sHtml += '<input id="' + sId + '" type="text" name="' + escapeHtml(oField.name) + '" value="' + escapeHtml(oField.value) + '">';
                    }
                });
                sHtml += '<div class="exf-ne-modal-error"></div></div><div class="exf-ne-modal-buttons">'
                    + '<button type="button" class="exf-ne-btn exf-ne-btn-text" data-action="cancel">' + escapeHtml(oT.CANCEL) + '</button>'
                    + '<button type="submit" class="exf-ne-btn exf-ne-btn-text exf-ne-btn-primary">' + escapeHtml(oT.OK) + '</button></div></form>';
                domOverlay.innerHTML = sHtml;
                oEditor._dom.root.appendChild(domOverlay);
                var domForm = domOverlay.querySelector('form');
                var domError = domOverlay.querySelector('.exf-ne-modal-error');
                var close = function (oResult) {
                    domOverlay.remove();
                    oEditor._dom.root.focus({ preventScroll: true });
                    fnResolve(oResult);
                };
                domForm.addEventListener('submit', function (oEvent) {
                    var oValues = {};
                    var sError = null;
                    oEvent.preventDefault();
                    aFields.forEach(function (oField) {
                        var sVal = domForm.elements[oField.name].value;
                        oValues[oField.name] = sVal;
                        if (!sError && oField.validate) {
                            sError = oField.validate(sVal);
                        }
                    });
                    if (sError) {
                        domError.textContent = sError;
                        return;
                    }
                    close(oValues);
                });
                domOverlay.querySelector('[data-action="cancel"]').addEventListener('click', function () { close(null); });
                domOverlay.addEventListener('keydown', function (oEvent) {
                    oEvent.stopPropagation();
                    if (oEvent.key === 'Escape') {
                        close(null);
                    }
                });
                var domFirst = domForm.querySelector('input, textarea');
                if (domFirst) {
                    domFirst.focus();
                }
            });
        },

        // ==================== X6 graph ====================

        _buildGraph: function () {
            var oEditor = this;
            var bRO = this.isReadOnly();
            this._router = {
                name: 'manhattan',
                args: {
                    padding: 20, step: 10, maxLoopCount: 3000, excludeShapes: [SHAPE_GROUP, SHAPE_IMPLICATION],
                    fallbackRouter: function (aVertices, oOptions, oView) {
                        if (!oEditor._routingWarning) {
                            oEditor._routingWarning = true;
                            setTimeout(function () { oEditor._renderStatus(); }, 0);
                        }
                        return X6.routerPresets.orth.call(this, aVertices, oOptions, oView);
                    }
                }
            };
            var oGraph = new X6.Graph({
                container: this._dom.graph,
                autoResize: true,
                async: false,
                background: { color: '#f8fafc' },
                grid: { size: GRID * 2, visible: true, type: 'dot', args: { color: '#cbd5e1', thickness: 1 } },
                scaling: { min: 0.2, max: 2 },
                panning: { enabled: true, modifiers: bRO ? null : 'alt', eventTypes: ['leftMouseDown', 'mouseWheel'] },
                mousewheel: { enabled: true, modifiers: ['ctrl', 'meta'], minScale: 0.2, maxScale: 2 },
                interacting: function (oView) {
                    if (bRO) {
                        return { nodeMovable: false, edgeMovable: false, edgeLabelMovable: false, arrowheadMovable: false, vertexMovable: false, vertexAddable: false, vertexDeletable: false, magnetConnectable: false };
                    }
                    var oData = oView && oView.cell && oView.cell.isNode() ? oView.cell.getData() : null;
                    // Implications cannot be moved while their node is busy
                    var sBusyAlias = oData ? (oData.implication ? oData.owner : oData.alias) : null;
                    if (sBusyAlias && oEditor._isNodeBusy(sBusyAlias)) {
                        return { nodeMovable: false, magnetConnectable: false, edgeMovable: false, edgeLabelMovable: false, arrowheadMovable: false };
                    }
                    return { edgeMovable: false, edgeLabelMovable: false, arrowheadMovable: false };
                },
                connecting: {
                    allowBlank: false, allowNode: false, allowEdge: false, allowLoop: true, allowMulti: 'withPort',
                    snap: { radius: 24 }, highlight: true, anchor: 'center', connectionPoint: 'anchor',
                    router: this._router,
                    connector: { name: 'rounded', args: { radius: 10 } },
                    validateMagnet: function (oArgs) {
                        // Gates can start edges on both sides of the border, so they are always magnetic
                        return !bRO && oEditor._allows('draw_edges') && (oArgs.magnet.getAttribute('data-direction') === 'out' || oArgs.magnet.getAttribute('data-gate') === 'true');
                    },
                    validateConnection: function (oArgs) {
                        if (bRO || !oArgs.sourcePort || !oArgs.targetPort || !oArgs.targetCell) {
                            return false;
                        }
                        var sSourceAlias = oArgs.sourceCell.getData().alias;
                        var sTargetAlias = oArgs.targetCell.getData().alias;
                        var sSourcePort = parsePortId(oArgs.sourcePort)[1];
                        var sTargetPort = parsePortId(oArgs.targetPort)[1];
                        // An in-port gate starts edges to the members of its group, an out-port gate ends edges from them
                        var bInnerSource = oEditor._isInnerGateEnd(sSourceAlias, sSourcePort, 'source');
                        var bInnerTarget = oEditor._isInnerGateEnd(sTargetAlias, sTargetPort, 'target');
                        if (!bInnerSource && parsePortId(oArgs.sourcePort)[0] !== 'out') {
                            return false;
                        }
                        if (!bInnerTarget && parsePortId(oArgs.targetPort)[0] !== 'in') {
                            return false;
                        }
                        if (bInnerSource && (sTargetAlias === sSourceAlias || !oEditor._isInside(sTargetAlias, sSourceAlias))) {
                            return false;
                        }
                        if (bInnerTarget && (sTargetAlias === sSourceAlias || !oEditor._isInside(sSourceAlias, sTargetAlias))) {
                            return false;
                        }
                        return true;
                    },
                    createEdge: function () {
                        return oGraph.createEdge({ attrs: { line: { stroke: COLOR_GROUP, strokeWidth: 2, targetMarker: { name: 'block', width: 8, height: 6 } } } });
                    }
                },
                highlighting: {
                    magnetAvailable: { name: 'className', args: { className: 'exf-ne-magnet-available' } },
                    magnetAdsorbed: { name: 'className', args: { className: 'exf-ne-magnet-adsorbed' } }
                }
            });
            this._x6 = oGraph;
            this._x6Selection = new X6.Selection({
                enabled: true, multiple: true, rubberband: true, modifiers: 'shift',
                movable: !bRO, showNodeSelectionBox: false, showEdgeSelectionBox: false,
                // Implications and their tethers belong to their node - they are never selected themselves
                filter: function (oCell) {
                    var oData = oCell.getData() || {};
                    return !oData.implication && !oData.tether;
                }
            });
            oGraph.use(this._x6Selection);
            if (!bRO) {
                oGraph.use(new X6.Snapline({ enabled: true, sharp: true }));
                // Groups can be resized manually. They cannot become smaller than their members: that is
                // enforced when the model is rendered (see _computeRects()).
                oGraph.use(new X6.Transform({
                    resizing: {
                        enabled: function (oNode) {
                            var oData = oNode.getData();
                            return !!(oData && oData.group && !oEditor._isNodeBusy(oData.alias));
                        },
                        minWidth: GROUP_MIN_WIDTH, minHeight: GROUP_MIN_HEIGHT, orthogonal: true, restrict: false, preserveAspectRatio: false
                    },
                    rotating: false
                }));
                oGraph.on('node:resized', function () {
                    oEditor._scheduleMoveCommit();
                });
            }
            oGraph.use(new X6.MiniMap({ container: this._dom.minimap, width: 160, height: 100, padding: 8 }));
            this._x6Export = new X6.Export();
            oGraph.use(this._x6Export);

            oGraph.on('selection:changed', function () {
                if (!oEditor._rendering) {
                    oEditor._syncSelectionFromGraph();
                }
            });
            oGraph.on('node:dblclick', function (oArgs) {
                var sAlias = ownerAliasOf(oArgs.node);
                oEditor._x6Selection.reset([oGraph.getCellById(nodeCellId(sAlias))]);
                oEditor.edit('node', sAlias);
            });
            // Clicking an implication selects its node: implications are edited together with their node
            oGraph.on('node:click', function (oArgs) {
                var oData = oArgs.node.getData() || {};
                if (oData.implication) {
                    oEditor._x6Selection.reset([oGraph.getCellById(nodeCellId(oData.owner))]);
                }
            });
            oGraph.on('edge:dblclick', function (oArgs) {
                if ((oArgs.edge.getData() || {}).tether) {
                    return;
                }
                oEditor._x6Selection.reset([oArgs.edge]);
                oEditor.edit('edge', oArgs.edge.id);
            });
            oGraph.on('blank:dblclick', function () {
                oEditor.edit('graph');
            });
            // Selected edges are covered by their waypoint/segment tools: the second click of a double-click lands on a
            // tool, which swallows it (and would add a waypoint), so `edge:dblclick` is never fired. Catch it before.
            this._dom.graph.addEventListener('mousedown', function (oEvent) {
                if (oEvent.detail !== 2 || oEvent.button !== 0) {
                    return;
                }
                var domTool = oEvent.target && oEvent.target.closest ? oEvent.target.closest('.x6-cell-tools') : null;
                var domCell = domTool ? domTool.closest('[data-cell-id]') : null;
                var oCell = domCell ? oGraph.getCellById(domCell.getAttribute('data-cell-id')) : null;
                if (oCell && oCell.isEdge() && !(oCell.getData() || {}).tether) {
                    oEvent.stopPropagation();
                    oEvent.preventDefault();
                    oEditor.edit('edge', oCell.id);
                }
            }, true);
            oGraph.on('node:contextmenu', function (oArgs) {
                oArgs.e.preventDefault();
                // Right-clicking a port opens the menu of the port
                var domMagnet = oArgs.e.target && oArgs.e.target.closest ? oArgs.e.target.closest('[port]') : null;
                if (domMagnet) {
                    oEditor._openPortContextMenu(oArgs.node.getData().alias, parsePortId(domMagnet.getAttribute('port'))[1], oArgs.e);
                    return;
                }
                // Implications offer the menu of their node
                var oNodeCell = oGraph.getCellById(nodeCellId(ownerAliasOf(oArgs.node)));
                if (!oEditor._x6Selection.isSelected(oNodeCell)) {
                    oEditor._x6Selection.reset([oNodeCell]);
                }
                oEditor._openContextMenu({ kind: 'node', key: ownerAliasOf(oArgs.node) }, oArgs.e);
            });
            oGraph.on('edge:contextmenu', function (oArgs) {
                oArgs.e.preventDefault();
                if ((oArgs.edge.getData() || {}).tether) {
                    return;
                }
                oEditor._x6Selection.reset([oArgs.edge]);
                oEditor._openContextMenu({ kind: 'edge', key: oArgs.edge.id }, oArgs.e);
            });
            oGraph.on('scale', function () {
                oEditor._updateToolbar();
            });
            oGraph.on('node:moving', function (oArgs) {
                // Spread edges would not follow the node - route them regularly until the next rendering
                if (oEditor._nudgedEdges && Object.keys(oEditor._nudgedEdges).length > 0) {
                    oEditor._restoreEdgeRoutes();
                }
                // Implications stay with their node - they cannot be dropped into groups
                oEditor._highlightDropTarget((oArgs.node.getData() || {}).implication ? null : oArgs.node);
            });
            oGraph.on('node:moved', function (oArgs) {
                oEditor._movedCells.add(oArgs.node);
                oEditor._scheduleMoveCommit();
            });
            oGraph.on('edge:change:vertices', function (oArgs) {
                if (oEditor._rendering || !oArgs.options || !oArgs.options.ui) {
                    return;
                }
                oEditor._changedRoutes.add(oArgs.edge.id);
                var mRouter = oArgs.edge.getRouter();
                if (!mRouter || (mRouter.name || mRouter) !== 'orth') {
                    // Manual waypoints take precedence over obstacle avoidance
                    oArgs.edge.setRouter({ name: 'orth' }, oArgs.options);
                }
            });
            oGraph.on('edge:connected', function (oArgs) {
                if (oEditor._rendering || !oArgs.isNew) {
                    return;
                }
                var oEdge = oArgs.edge;
                var oSource = oEdge.getSourceCell();
                var oTarget = oEdge.getTargetCell();
                var aFrom = parsePortId(oEdge.getSourcePortId());
                var aTo = parsePortId(oEdge.getTargetPortId());
                oGraph.removeCell(oEdge);
                if (oSource && oTarget) {
                    oEditor._connect(oSource.getData().alias, aFrom[1], oTarget.getData().alias, aTo[1]);
                }
            });
            // Vertex tools finish their drags on mouseup
            this._on(document, 'mouseup', function () {
                if (oEditor._changedRoutes.size > 0) {
                    setTimeout(function () { oEditor._commitRoutes(); }, 0);
                }
            });
        },

        _syncSelectionFromGraph: function () {
            var oEditor = this;
            this._selection = this._x6Selection.getSelectedCells()
                .filter(function (oCell) {
                    // During re-rendering the selection may still contain removed cells
                    return oEditor._x6.hasCell(oCell.id) && (!oCell.isNode() || (oCell.getData() && oCell.getData().alias));
                })
                .map(function (oCell) {
                    return oCell.isNode() ? { kind: 'node', key: oCell.getData().alias } : { kind: 'edge', key: oCell.id };
                });
            this._x6.getEdges().forEach(function (oEdge) {
                var bSelected = oEditor._x6Selection.isSelected(oEdge);
                if (!bSelected && oEdge.hasTools()) {
                    oEdge.removeTools();
                } else if (bSelected && !oEdge.hasTools() && !oEditor.isReadOnly() && oEditor._isEdgeLongEnoughForHandles(oEdge)) {
                    oEdge.addTools([
                        { name: 'vertices', args: { attrs: { fill: COLOR_GROUP, stroke: 'white' } } },
                        { name: 'segments', args: { attrs: { fill: COLOR_GROUP, stroke: 'white' } } }
                    ]);
                }
            });
            this._updateToolbar();
            this._renderDetails();
        },

        /**
         * Short edges get no waypoint handles: there is no room for them and the automatic route is the best choice
         * 
         * Edges with waypoints keep their handles to be able to remove them.
         * 
         * @param {object} oEdge - X6 edge
         * @return {boolean}
         */
        _isEdgeLongEnoughForHandles: function (oEdge) {
            if (oEdge.getVertices().length > 0) {
                return true;
            }
            var oFrom = oEdge.getSourcePoint();
            var oTo = oEdge.getTargetPoint();
            return Math.abs(oTo.x - oFrom.x) + Math.abs(oTo.y - oFrom.y) >= EDGE_HANDLES_MIN_LENGTH;
        },

        /**
         * Adds a new edge between two ports and lets the server render it
         */
        _connect: function (sFrom, sFromPort, sTo, sToPort) {
            var oEditor = this;
            var oDuplicate = this._graphModel.edges.find(function (oEdge) {
                return oEdge.from_node_alias === sFrom && oEdge.from_port_alias === sFromPort && oEdge.to_node_alias === sTo && oEdge.to_port_alias === sToPort;
            });
            if (oDuplicate) {
                return;
            }
            this._call('edge/render', { data: this.getData(), edge: { from_node_alias: sFrom, from_port_alias: sFromPort, to_node_alias: sTo, to_port_alias: sToPort } })
                .then(function (oRendered) {
                    oRendered._id = oEditor._newEdgeId();
                    oEditor._graphModel.edges.push(oRendered);
                    oEditor._commit([{ kind: 'edge', key: oRendered._id }]);
                })
                .catch(function () {});
        },

        _scheduleMoveCommit: function () {
            var oEditor = this;
            if (this._pendingMoves) {
                return;
            }
            this._pendingMoves = true;
            setTimeout(function () {
                oEditor._pendingMoves = false;
                oEditor._commitMoves();
            }, 0);
        },

        /**
         * Takes over node positions from the canvas after dragging and assigns a dropped node to a group
         */
        _commitMoves: function () {
            var oEditor = this;
            var bChanged = false;
            var aMoved = Array.from(this._movedCells);
            this._movedCells.clear();
            this._highlightDropTarget(null);
            this._x6.getNodes().forEach(function (oCell) {
                if ((oCell.getData() || {}).implication) {
                    bChanged = oEditor._takeImplicationPosition(oCell) || bChanged;
                    return;
                }
                var oNode = oEditor._findNode(oCell.getData().alias);
                if (!oNode) {
                    return;
                }
                var oPos = oCell.position();
                var oDiagram = isPlainObject(oNode.diagram) ? oNode.diagram : {};
                if (oEditor._isGroup(oNode)) {
                    // Groups keep the size they have now (also if they grew to fit their members) as their minimum size
                    var oSize = oCell.size();
                    var oRect = { x: Math.round(oPos.x), y: Math.round(oPos.y), width: Math.round(oSize.width), height: Math.round(oSize.height) };
                    if (['x', 'y', 'width', 'height'].some(function (sKey) { return oDiagram[sKey] !== oRect[sKey]; })) {
                        oNode.diagram = Object.assign({}, oDiagram, oRect);
                        bChanged = true;
                    }
                    return;
                }
                var iX = snap(oPos.x);
                var iY = snap(oPos.y);
                if (oDiagram.x !== iX || oDiagram.y !== iY) {
                    oNode.diagram = Object.assign({}, oDiagram, { x: iX, y: iY });
                    bChanged = true;
                }
            });
            // A single dragged node (or group with its members) may be dropped into another group or out of one
            if (aMoved.length === 1 && this._selection.filter(function (oSel) { return oSel.kind === 'node'; }).length <= 1) {
                var oCell = aMoved[0];
                var oNode = this._findNode(oCell.getData().alias);
                if (oNode) {
                    var sParent = this._findGroupAt(oCell.getBBox(), oNode.alias);
                    if ((oNode.group_parent_alias || null) !== sParent) {
                        oNode.group_parent_alias = sParent;
                        bChanged = true;
                    }
                }
            }
            if (bChanged) {
                this._commit(this._selection);
            }
        },

        /**
         * Saves the position of a dragged implication relative to its node in `diagram.implications` of the node
         * 
         * Positions of implications, that do not exist anymore, are removed at the same time.
         * 
         * @param {object} oCell - X6 node of the implication
         * @return {boolean} - TRUE if the model was changed
         */
        _takeImplicationPosition: function (oCell) {
            var oData = oCell.getData() || {};
            var oNode = this._findNode(oData.owner);
            var oNodeCell = oNode ? this._x6.getCellById(nodeCellId(oNode.alias)) : null;
            if (!oNodeCell) {
                return false;
            }
            var oPos = oCell.position();
            var oNodePos = oNodeCell.position();
            var oRel = {
                x: Math.round(oPos.x + IMPLICATION_RADIUS - oNodePos.x),
                y: Math.round(oPos.y + IMPLICATION_RADIUS - oNodePos.y)
            };
            // Nodes and their implications are moved together - only a moved implication changes its position
            if (oData.rel && Math.abs(oData.rel.x - oRel.x) < 1 && Math.abs(oData.rel.y - oRel.y) < 1) {
                return false;
            }
            var oDiagram = Object.assign({}, isPlainObject(oNode.diagram) ? oNode.diagram : {});
            var oOld = isPlainObject(oDiagram.implications) ? oDiagram.implications : {};
            var oPositions = {};
            (oNode.implications || []).forEach(function (oImpl) {
                if (oImpl.alias === oData.implication) {
                    oPositions[oImpl.alias] = oRel;
                } else if (isPlainObject(oOld[oImpl.alias])) {
                    oPositions[oImpl.alias] = oOld[oImpl.alias];
                }
            });
            oDiagram.implications = oPositions;
            oNode.diagram = oDiagram;
            return true;
        },

        _commitRoutes: function () {
            var oEditor = this;
            var bChanged = false;
            this._changedRoutes.forEach(function (sId) {
                var oCell = oEditor._x6.getCellById(sId);
                var oEdge = oEditor._findEdge(sId);
                if (!oCell || !oEdge) {
                    return;
                }
                var aVertices = oCell.getVertices().map(function (oPoint) { return { x: Math.round(oPoint.x), y: Math.round(oPoint.y) }; });
                var aOld = (isPlainObject(oEdge.diagram) && oEdge.diagram.vertices) || [];
                if (JSON.stringify(aVertices) !== JSON.stringify(aOld)) {
                    oEdge.diagram = Object.assign({}, isPlainObject(oEdge.diagram) ? oEdge.diagram : {});
                    if (aVertices.length > 0) {
                        oEdge.diagram.vertices = aVertices;
                    } else {
                        delete oEdge.diagram.vertices;
                    }
                    bChanged = true;
                }
            });
            this._changedRoutes.clear();
            if (bChanged) {
                this._commit(this._selection);
            }
        },

        /**
         * Returns the alias of the innermost group overlapping the rectangle - excluding sMovingAlias and its members
         * 
         * A single pixel of overlap is enough. If the rectangle overlaps multiple groups of the same depth, the one
         * with the largest overlapping area wins. Groups completely covered by the rectangle are ignored: 
         * a frame cannot become the child of a smaller group it covers.
         * 
         * @param {{x: number, y: number, width: number, height: number}} oRect
         * @param {string|null} sMovingAlias
         * @return {string|null}
         */
        _findGroupAt: function (oRect, sMovingAlias) {
            var oEditor = this;
            var sFound = null;
            var iDepthFound = -1;
            var fAreaFound = 0;
            this._graphModel.nodes.forEach(function (oNode) {
                if (!oEditor._isGroup(oNode) || (sMovingAlias && oEditor._isInside(oNode.alias, sMovingAlias))) {
                    return;
                }
                var oCell = oEditor._x6.getCellById(nodeCellId(oNode.alias));
                if (!oCell) {
                    return;
                }
                var oBBox = oCell.getBBox();
                var fOverlapX = Math.min(oRect.x + oRect.width, oBBox.x + oBBox.width) - Math.max(oRect.x, oBBox.x);
                var fOverlapY = Math.min(oRect.y + oRect.height, oBBox.y + oBBox.height) - Math.max(oRect.y, oBBox.y);
                if (fOverlapX <= 0 || fOverlapY <= 0) {
                    return;
                }
                var bCovered = oRect.x <= oBBox.x && oRect.y <= oBBox.y
                    && oRect.x + oRect.width >= oBBox.x + oBBox.width && oRect.y + oRect.height >= oBBox.y + oBBox.height;
                if (bCovered) {
                    return;
                }
                var iDepth = oEditor._getDepth(oNode);
                var fArea = fOverlapX * fOverlapY;
                if (iDepth > iDepthFound || (iDepth === iDepthFound && fArea > fAreaFound)) {
                    iDepthFound = iDepth;
                    fAreaFound = fArea;
                    sFound = oNode.alias;
                }
            });
            return sFound;
        },

        _highlightDropTarget: function (oMovingCell) {
            var sTarget = null;
            if (oMovingCell && this._selection.filter(function (oSel) { return oSel.kind === 'node'; }).length <= 1) {
                sTarget = this._findGroupAt(oMovingCell.getBBox(), oMovingCell.getData().alias);
            }
            this._setDropTarget(sTarget);
        },

        /**
         * Highlights the group, that will receive the node being dragged (or removes the highlight if NULL)
         * 
         * @param {string|null} sTarget
         */
        _setDropTarget: function (sTarget) {
            var oEditor = this;
            if (sTarget === this._dropTarget) {
                return;
            }
            [this._dropTarget, sTarget].forEach(function (sAlias, iIdx) {
                var oCell = sAlias ? oEditor._x6.getCellById(nodeCellId(sAlias)) : null;
                var oView = oCell ? oEditor._x6.findViewByCell(oCell) : null;
                if (oView) {
                    oView.container.classList.toggle('exf-ne-drop-target', iIdx === 1);
                }
            });
            this._dropTarget = sTarget;
        },

        _getDepth: function (oNode) {
            var iDepth = 0;
            var oCurrent = oNode;
            while (oCurrent && oCurrent.group_parent_alias && iDepth < 100) {
                oCurrent = this._findNode(oCurrent.group_parent_alias);
                iDepth++;
            }
            return iDepth;
        },

        _getViewportCenter: function () {
            var oRect = this._dom.graph.getBoundingClientRect();
            return this._x6.clientToLocal(oRect.left + oRect.width / 2, oRect.top + oRect.height / 2);
        },

        /**
         * Centers the canvas on the given node if it is not completely visible
         */
        _ensureVisible: function (sAlias) {
            var oCell = this._x6.getCellById(nodeCellId(sAlias));
            if (!oCell) {
                return;
            }
            var oRect = this._dom.graph.getBoundingClientRect();
            var oTopLeft = this._x6.clientToLocal(oRect.left, oRect.top);
            var oBottomRight = this._x6.clientToLocal(oRect.right, oRect.bottom);
            var oBBox = oCell.getBBox();
            if (oBBox.x < oTopLeft.x || oBBox.y < oTopLeft.y || oBBox.x + oBBox.width > oBottomRight.x || oBBox.y + oBBox.height > oBottomRight.y) {
                this._x6.centerCell(oCell);
            }
        },

        /**
         * Returns the center point for a new node near the given point, that does not overlap other non-group nodes.
         * Searches to the right first, then in the next rows below.
         */
        _findFreeSpot: function (oCenter, iWidth, iHeight) {
            var oEditor = this;
            var oRects = this._computeRects();
            var aRects = this._graphModel.nodes
                .filter(function (oNode) { return !oEditor._isGroup(oNode); })
                .map(function (oNode) { return oRects[oNode.alias]; });
            var iGap = GRID * 8;
            var overlaps = function (fX, fY) {
                return aRects.some(function (o) {
                    return fX < o.x + o.width + iGap && fX + iWidth + iGap > o.x
                        && fY < o.y + o.height + iGap && fY + iHeight + iGap > o.y;
                });
            };
            for (var iRow = 0; iRow < 20; iRow++) {
                for (var iCol = 0; iCol < 6; iCol++) {
                    var fX = oCenter.x - iWidth / 2 + iCol * (iWidth + iGap);
                    var fY = oCenter.y - iHeight / 2 + iRow * (iHeight + iGap);
                    if (!overlaps(fX, fY)) {
                        return { x: fX + iWidth / 2, y: fY + iHeight / 2 };
                    }
                }
            }
            return oCenter;
        },

        _fit: function () {
            var oGraph = this._x6;
            if (oGraph.getCells().length > 0) {
                oGraph.zoomToFit({ padding: 40, maxScale: 1 });
            } else {
                oGraph.zoomTo(1);
                oGraph.translate(0, 0);
            }
            this._updateToolbar();
        },

        /**
         * Computes the bounding boxes of all nodes - groups wrap their members
         */
        _computeRects: function () {
            var oEditor = this;
            var oRects = {};
            var compute = function (oNode, aVisiting) {
                if (oRects[oNode.alias]) {
                    return oRects[oNode.alias];
                }
                var oDiagram = isPlainObject(oNode.diagram) ? oNode.diagram : {};
                var oRect;
                var aFree = oEditor._isGroup(oNode) ? oEditor._getChildren(oNode.alias).filter(function (oChild) { return aVisiting.indexOf(oChild.alias) === -1; }) : [];
                // Gates need a lane inside the group - members must not cover them
                var iLaneLeft = laneSize(oNode, 'left');
                var iLaneRight = laneSize(oNode, 'right');
                var iLaneTop = laneSize(oNode, 'top');
                var iLaneBottom = laneSize(oNode, 'bottom');
                var bGates = iLaneLeft + iLaneRight + iLaneTop + iLaneBottom > 0;
                var iMinWidth = bGates ? Math.max(GROUP_MIN_WIDTH, iLaneLeft + iLaneRight + 200, GATE_MIN_PITCH * Math.max(oEditor._countPortsOnSide(oNode, 'top'), oEditor._countPortsOnSide(oNode, 'bottom'))) : GROUP_MIN_WIDTH;
                var iMinHeight = Math.max(GROUP_MIN_HEIGHT, iLaneTop + iLaneBottom + GROUP_HEADER + 80, GATE_MIN_PITCH * Math.max(oEditor._countPortsOnSide(oNode, 'left'), oEditor._countPortsOnSide(oNode, 'right')) + GROUP_HEADER);
                if (aFree.length > 0) {
                    var aChildRects = aFree.map(function (oChild) { return compute(oChild, aVisiting.concat([oNode.alias])); });
                    var fMinX = Math.min.apply(null, aChildRects.map(function (o) { return o.x; }));
                    var fMinY = Math.min.apply(null, aChildRects.map(function (o) { return o.y; }));
                    var fMaxX = Math.max.apply(null, aChildRects.map(function (o) { return o.x + o.width; }));
                    var fMaxY = Math.max.apply(null, aChildRects.map(function (o) { return o.y + o.height; }));
                    oRect = {
                        x: fMinX - GROUP_PADDING - iLaneLeft,
                        y: fMinY - GROUP_PADDING - GROUP_HEADER - iLaneTop,
                        width: Math.max(iMinWidth, fMaxX - fMinX + 2 * GROUP_PADDING + iLaneLeft + iLaneRight),
                        height: Math.max(iMinHeight, fMaxY - fMinY + 2 * GROUP_PADDING + GROUP_HEADER + iLaneTop + iLaneBottom)
                    };
                    // A group never shrinks by itself: the size set by the user (or reached earlier) is the minimum.
                    // The group only grows to fit its members.
                    if (['x', 'y', 'width', 'height'].every(function (sKey) { return typeof oDiagram[sKey] === 'number'; })) {
                        var fLeft = Math.min(oRect.x, oDiagram.x);
                        var fTop = Math.min(oRect.y, oDiagram.y);
                        var fRight = Math.max(oRect.x + oRect.width, oDiagram.x + Math.max(iMinWidth, oDiagram.width));
                        var fBottom = Math.max(oRect.y + oRect.height, oDiagram.y + Math.max(iMinHeight, oDiagram.height));
                        oRect = { x: fLeft, y: fTop, width: fRight - fLeft, height: fBottom - fTop };
                    }
                } else if (oEditor._isGroup(oNode)) {
                    oRect = {
                        x: oDiagram.x || 0, y: oDiagram.y || 0,
                        width: Math.max(iMinWidth, oDiagram.width || 0) || GROUP_MIN_WIDTH,
                        height: Math.max(iMinHeight, oDiagram.height || 0) || GROUP_MIN_HEIGHT
                    };
                } else {
                    oRect = { x: oDiagram.x || 0, y: oDiagram.y || 0, width: oDiagram.width || NODE_WIDTH, height: oDiagram.height || NODE_HEIGHT };
                }
                oRects[oNode.alias] = oRect;
                return oRect;
            };
            this._graphModel.nodes.forEach(function (oNode) { compute(oNode, []); });
            return oRects;
        },

        /**
         * Returns the number of ports of the node on the given side
         */
        _countPortsOnSide: function (oNode, sSide) {
            return connectorsOf(oNode).filter(function (oPort) { return portSide(oPort) === sSide; }).length;
        },

        /**
         * Returns the glyph of an icon: its character and the font to draw it with in SVG
         * 
         * The facade only knows icons as CSS classes. The glyph is read from the CSS of a temporary element, so 
         * it works for every icon font of the facade.
         * 
         * @param {string} sIcon
         * @return {{char: string, family: string, weight: string}}
         */
        _getIconGlyph: function (sIcon) {
            this._glyphCache = this._glyphCache || {};
            if (!this._glyphCache[sIcon]) {
                var domIcon = document.createElement('i');
                domIcon.className = this._opts.iconClass(sIcon);
                domIcon.style.cssText = 'position:absolute;visibility:hidden;';
                this._dom.root.appendChild(domIcon);
                var oStyle = window.getComputedStyle(domIcon, '::before');
                var sContent = oStyle.content;
                var oGlyph = { char: '', family: oStyle.fontFamily, weight: oStyle.fontWeight };
                if (sContent && sContent !== 'none' && sContent !== 'normal') {
                    oGlyph.char = sContent.replace(/^["']|["']$/g, '');
                }
                this._dom.root.removeChild(domIcon);
                this._glyphCache[sIcon] = oGlyph.char ? oGlyph : { char: '\u2022', family: 'inherit', weight: '400' };
            }
            return this._glyphCache[sIcon];
        },

        /**
         * Sorts the ports of each side by the position of the nodes they are connected to - to avoid crossing edges
         * 
         * Ports on the left and right are sorted top-down, ports on the top and bottom left-to-right. Ports without
         * edges keep their position relative to each other and are placed after the connected ones.
         * 
         * @param {object} oNode
         * @param {object[]} aPorts
         * @return {object[]}
         */
        _sortPortsByPosition: function (oNode, aPorts) {
            var oEditor = this;
            var centerOf = function (sAlias, sAxis) {
                var oOther = oEditor._findNode(sAlias);
                var oDiagram = oOther && isPlainObject(oOther.diagram) ? oOther.diagram : null;
                if (!oDiagram || typeof oDiagram[sAxis] !== 'number') {
                    return null;
                }
                var fSize = sAxis === 'x' ? (oDiagram.width || NODE_WIDTH) : (oDiagram.height || NODE_HEIGHT);
                return oDiagram[sAxis] + fSize / 2;
            };
            var aKeyed = aPorts.map(function (oPort, iIdx) {
                var sSide = portSide(oPort);
                var sAxis = (sSide === 'left' || sSide === 'right') ? 'y' : 'x';
                var aCenters = [];
                oEditor._graphModel.edges.forEach(function (oEdge) {
                    var sOther = null;
                    if (oEdge.from_node_alias === oNode.alias && oEdge.from_port_alias === oPort.alias) {
                        sOther = oEdge.to_node_alias;
                    } else if (oEdge.to_node_alias === oNode.alias && oEdge.to_port_alias === oPort.alias) {
                        sOther = oEdge.from_node_alias;
                    }
                    var fCenter = sOther !== null && sOther !== oNode.alias ? centerOf(sOther, sAxis) : null;
                    if (fCenter !== null) {
                        aCenters.push(fCenter);
                    }
                });
                var fKey = aCenters.length > 0 ? aCenters.reduce(function (fSum, fVal) { return fSum + fVal; }, 0) / aCenters.length : Infinity;
                return { port: oPort, side: sSide, key: fKey, index: iIdx };
            });
            aKeyed.sort(function (oA, oB) {
                if (oA.side !== oB.side) {
                    return oA.index - oB.index;
                }
                return (oA.key === oB.key ? 0 : (oA.key < oB.key ? -1 : 1)) || (oA.index - oB.index);
            });
            return aKeyed.map(function (oItem) { return oItem.port; });
        },

        /**
         * Builds the X6 ports of a node: small dots for ports and bubbles with an icon inside for gates
         * 
         * A gate is a connector of a group, that is used on both sides of the border: from the outside like a regular
         * port and from the inside by the members of the group. An in-gate starts edges to the first members,
         * an out-gate collects edges from the last members. Each gate is a single X6 port - see `_edgePortId()`.
         * 
         * The icon of a gate is its own `icon`, the default icon of its node (`gate_icons`) or the first letter
         * of its name.
         * 
         * @param {object} oNode
         * @param {{width: number, height: number}} oRect
         * @param {string} sColor
         * @param {string} sFontFamily
         * @return {{groups: object, items: object[]}}
         */
        _buildPorts: function (oNode, oRect, sColor, sFontFamily) {
            var oEditor = this;
            var aPorts = connectorsOf(oNode);
            var oGateIcons = isPlainObject(oNode.gate_icons) ? oNode.gate_icons : {};
            var bGates = (oNode.gates || []).length > 0;
            if (!bGates && layoutRulesOf(this._graphModel).port_order === 'by_position') {
                aPorts = this._sortPortsByPosition(oNode, aPorts);
            }
            var oLabelPositions = { left: 'right', right: 'left', top: 'bottom', bottom: 'top' };
            var oSideCounts = {};
            aPorts.forEach(function (oPort) {
                var sSide = portSide(oPort);
                oSideCounts[sSide] = (oSideCounts[sSide] || 0) + 1;
            });
            var oGroups = {};
            SIDES.forEach(function (sSide) {
                oGroups[sSide] = {
                    // Nodes with gates place all connectors explicitly
                    position: bGates ? 'absolute' : sSide,
                    label: { position: { name: oLabelPositions[sSide], args: { offset: 9 } } },
                    attrs: { circle: { r: 5, stroke: sColor, strokeWidth: 1.5, fill: '#fff' }, text: { fontSize: 9, fill: '#64748b' } }
                };
            });
            // Gates are bubbles with an icon (font glyph, SVG image or a letter) inside - no extra shapes
            oGroups.gate = {
                position: 'absolute',
                markup: [
                    { tagName: 'circle', selector: 'circle', className: 'exf-ne-gate-circle' },
                    { tagName: 'text', selector: 'glyph' },
                    { tagName: 'image', selector: 'svg' },
                    { tagName: 'text', selector: 'caption' }
                ],
                attrs: { circle: { r: GATE_RADIUS, stroke: sColor, strokeWidth: 2, fill: '#fff' } }
            };
            var oSideIndex = {};
            var aOuter = [];
            aPorts.forEach(function (oPort) {
                var sSide = portSide(oPort);
                var iIdx = oSideIndex[sSide] = (oSideIndex[sSide] === undefined ? 0 : oSideIndex[sSide] + 1);
                var fRatio = (iIdx + 0.5) / oSideCounts[sSide];
                var oAt = { // position of the connector on the border
                    left: { x: 0, y: oRect.height * fRatio }, right: { x: oRect.width, y: oRect.height * fRatio },
                    top: { x: oRect.width * fRatio, y: 0 }, bottom: { x: oRect.width * fRatio, y: oRect.height }
                }[sSide];
                if (!oPort.gate) {
                    aOuter.push({
                        id: portId(oPort.direction, oPort.alias),
                        group: sSide,
                        args: bGates ? oAt : undefined,
                        attrs: {
                            circle: { magnet: oPort.direction === 'out' ? true : 'passive', 'data-direction': oPort.direction, 'data-alias': oPort.alias },
                            text: { text: (!oNode.hide_port_labels && (oSideCounts[sSide] > 1 || !!oPort.name)) ? (oPort.name || oPort.alias) : '' }
                        }
                    });
                    return;
                }
                var sIcon = oPort.icon || oGateIcons[oPort.alias] || null;
                var iIconSize = Math.round(GATE_RADIUS * 1.15);
                var oGlyphAttrs = { text: '' };
                var oSvgAttrs = { href: '', width: 0, height: 0 };
                if (sIcon && isSvgIcon(sIcon)) {
                    oSvgAttrs = { href: svgImageUrl(sIcon, sColor), x: -iIconSize / 2, y: -iIconSize / 2, width: iIconSize, height: iIconSize, pointerEvents: 'none' };
                } else {
                    var oGlyph = sIcon
                        ? oEditor._getIconGlyph(sIcon)
                        : { char: String(oPort.name || oPort.alias).charAt(0).toUpperCase(), family: sFontFamily, weight: '700' };
                    oGlyphAttrs = {
                        text: oGlyph.char, x: 0, y: 0, textAnchor: 'middle', textVerticalAnchor: 'middle',
                        fontFamily: oGlyph.family, fontWeight: oGlyph.weight, fontSize: iIconSize, fill: sColor, pointerEvents: 'none'
                    };
                }
                aOuter.push({
                    id: portId(oPort.direction, oPort.alias),
                    group: 'gate',
                    args: oAt,
                    attrs: {
                        // Gates are magnetic on both sides: in-gates start the members, out-gates collect from them
                        circle: { magnet: true, 'data-direction': oPort.direction, 'data-alias': oPort.alias, 'data-gate': 'true' },
                        glyph: oGlyphAttrs,
                        svg: oSvgAttrs,
                        // The name (only if the port has one) is placed inside the group next to the bubble, so it does not cover the edges
                        caption: {
                            text: oPort.name ? wrapText(oPort.name, 120, 1, '600 10px ' + sFontFamily) : '',
                            x: sSide === 'right' ? -GATE_RADIUS - 6 : GATE_RADIUS + 6,
                            y: { left: -GATE_RADIUS - 2, right: -GATE_RADIUS - 2, top: GATE_RADIUS + 4, bottom: -GATE_RADIUS - 4 }[sSide],
                            textAnchor: sSide === 'right' ? 'end' : 'start', textVerticalAnchor: 'middle',
                            fontSize: 10, fontWeight: 600, fill: '#475569', pointerEvents: 'none'
                        }
                    }
                });
            });
            return { groups: oGroups, items: aOuter };
        },

        /**
         * Builds the X6 cells for the implications of a node: a small circle per implication and a dotted tether
         * 
         * Implications are placed in a row on the top border of the node by default. Once dragged, they keep 
         * their position relative to the node (`diagram.implications`). The tether makes clear, which node an
         * implication belongs to if it is placed further away. It is drawn behind the node and the circle, so it
         * remains invisible as long as the implication is attached to the border.
         * 
         * The icon is drawn as SVG text or image (not HTML) so it is included in PNG exports too.
         * 
         * @param {object} oNode
         * @param {{x: number, y: number, width: number, height: number}} oRect
         * @param {string} sNodeColor
         * @param {string} sFontFamily
         * @return {{nodes: object[], edges: object[]}}
         */
        _buildImplicationCells: function (oNode, oRect, sNodeColor, sFontFamily) {
            var oEditor = this;
            var oResult = { nodes: [], edges: [] };
            var aImplications = Array.isArray(oNode.implications) ? oNode.implications : [];
            var oPositions = (isPlainObject(oNode.diagram) && isPlainObject(oNode.diagram.implications)) ? oNode.diagram.implications : {};
            // Keep the default row away from the tip of pointed shapes
            var iInset = IMPLICATION_INSET + (!this._isGroup(oNode) && oNode.shape === 'start' ? NODE_TIP : 0);
            var iIconSize = 12;
            aImplications.forEach(function (oImpl, iIdx) {
                if (!oImpl || !oImpl.alias) {
                    return;
                }
                var oSaved = oPositions[oImpl.alias];
                var oRel = (isPlainObject(oSaved) && typeof oSaved.x === 'number' && typeof oSaved.y === 'number')
                    ? { x: oSaved.x, y: oSaved.y }
                    : { x: oRect.width - iInset - (aImplications.length - 1 - iIdx) * IMPLICATION_PITCH, y: 0 };
                var sColor = oImpl.color || COLOR_IMPLICATION;
                var oGlyphAttrs = { text: '' };
                var oSvgAttrs = { href: '', width: 0, height: 0 };
                if (oImpl.icon && isSvgIcon(oImpl.icon, oImpl.icon_set)) {
                    oSvgAttrs = { href: svgImageUrl(oImpl.icon, sColor), x: IMPLICATION_RADIUS - iIconSize / 2, y: IMPLICATION_RADIUS - iIconSize / 2, width: iIconSize, height: iIconSize, pointerEvents: 'none' };
                } else {
                    var oGlyph = oImpl.icon
                        ? oEditor._getIconGlyph(oImpl.icon)
                        : { char: String(oImpl.name || oImpl.alias).charAt(0).toUpperCase(), family: sFontFamily, weight: '700' };
                    oGlyphAttrs = {
                        text: oGlyph.char, refX: '50%', refY: '50%', textAnchor: 'middle', textVerticalAnchor: 'middle',
                        fontFamily: oGlyph.family, fontWeight: oGlyph.weight, fontSize: oImpl.icon ? 11 : 10, fill: sColor, pointerEvents: 'none'
                    };
                }
                var sCellId = implicationCellId(oNode.alias, oImpl.alias);
                oResult.nodes.push({
                    id: sCellId,
                    shape: SHAPE_IMPLICATION,
                    x: oRect.x + oRel.x - IMPLICATION_RADIUS,
                    y: oRect.y + oRel.y - IMPLICATION_RADIUS,
                    width: 2 * IMPLICATION_RADIUS,
                    height: 2 * IMPLICATION_RADIUS,
                    // Above the node and the members of groups
                    zIndex: 110,
                    data: { implication: oImpl.alias, owner: oNode.alias, rel: oRel },
                    attrs: {
                        body: { fill: '#ffffff', stroke: sNodeColor, strokeOpacity: 0.6, strokeWidth: 1.2 },
                        glyph: oGlyphAttrs,
                        svg: oSvgAttrs
                    }
                });
                oResult.edges.push({
                    id: 'tether:' + sCellId,
                    shape: 'edge',
                    // Behind nodes: the tether is only visible between the node and a detached implication
                    zIndex: 45,
                    data: { tether: true },
                    source: { cell: nodeCellId(oNode.alias), anchor: { name: 'center' }, connectionPoint: { name: 'boundary' } },
                    target: { cell: sCellId, anchor: { name: 'center' }, connectionPoint: { name: 'boundary' } },
                    router: { name: 'normal' },
                    connector: { name: 'normal' },
                    attrs: {
                        line: { stroke: COLOR_TETHER, strokeWidth: 1, strokeDasharray: '2 3', sourceMarker: null, targetMarker: null, pointerEvents: 'none' },
                        wrap: { pointerEvents: 'none' }
                    }
                });
            });
            return oResult;
        },

        /**
         * Adds a tooltip with name and description to every implication of a rendered node
         * 
         * @param {object} oNode
         */
        _renderImplicationTooltips: function (oNode) {
            var oEditor = this;
            (oNode.implications || []).forEach(function (oImpl) {
                var oCell = oImpl && oImpl.alias ? oEditor._x6.getCellById(implicationCellId(oNode.alias, oImpl.alias)) : null;
                var oView = oCell ? oEditor._x6.findViewByCell(oCell) : null;
                if (!oView) {
                    return;
                }
                var domTitle = document.createElementNS('http://www.w3.org/2000/svg', 'title');
                domTitle.textContent = (oImpl.name || oImpl.alias) + (oImpl.description ? '\n' + oImpl.description : '');
                oView.container.appendChild(domTitle);
            });
        },

        _buildNodeCell: function (oNode, oRect) {
            var bGroup = this._isGroup(oNode);
            var sColor = this._resolveColor(oNode.color) || (bGroup ? COLOR_GROUP : COLOR_DEFAULT);
            var iDepth = this._getDepth(oNode);
            var sType = oNode.type_caption || oNode.type_name || shortClassName(oNode['class']);
            var sNodeIcon = oNode.icon || (bGroup ? 'object-group' : 'square-o');
            var oIconAttrs = isSvgIcon(sNodeIcon, oNode.icon_set)
                ? { 'class': 'exf-ne-svg-icon' + (oNode.icon_set === 'svg_colored' ? ' exf-ne-svg-colored' : ''), style: svgIconStyle(sNodeIcon, oNode.icon_set) }
                : { 'class': this._opts.iconClass(sNodeIcon, oNode.icon_set) };
            var bLoop = bGroup && oNode.group_kind === 'loop';
            var bShowDescription = !bGroup && !!oNode.description;
            var sFontFamily = window.getComputedStyle(this._dom.root).fontFamily || 'sans-serif';
            // Pointed shapes draw an outline path instead of the rectangle and keep the content away from the tip
            var sOutline = bGroup ? null : nodeOutlinePath(oNode.shape, oRect.width, oRect.height);
            var iInsetLeft = sOutline && oNode.shape === 'end' ? NODE_TIP : 0;
            var iInsetRight = sOutline && oNode.shape === 'start' ? NODE_TIP : 0;
            var oBodyStyle = {
                fill: bLoop ? (iDepth % 2 === 0 ? '#fffaf2' : '#fff1dc') : (bGroup ? (iDepth % 2 === 0 ? '#f5f3ff' : '#ede9fe') : '#ffffff'),
                stroke: bLoop ? sColor : (bGroup ? '#c4b5fd' : '#cbd5e1'),
                strokeWidth: bLoop ? 1.5 : 1
            };
            return {
                id: nodeCellId(oNode.alias),
                shape: bGroup ? SHAPE_GROUP : SHAPE_NODE,
                x: oRect.x, y: oRect.y, width: oRect.width, height: oRect.height,
                zIndex: bGroup ? 1 + iDepth : 100,
                data: { alias: oNode.alias, group: bGroup },
                attrs: {
                    // The rectangle stays (transparent) for pointed shapes, so the whole bounding box remains clickable
                    body: sOutline
                        ? { fill: 'transparent', stroke: 'none', rx: 0, ry: 0 }
                        : Object.assign({ rx: oNode.shape === 'rect' ? 2 : 10, ry: oNode.shape === 'rect' ? 2 : 10, strokeDasharray: (bGroup && !bLoop) ? '6 4' : '' }, oBodyStyle),
                    outline: sOutline
                        ? Object.assign({ d: sOutline }, oBodyStyle)
                        : { d: '', fill: 'none', stroke: 'none' },
                    header: bLoop
                        ? { x: 0, y: 0, width: oRect.width, height: GROUP_HEADER, rx: 10, ry: 10, fill: sColor, fillOpacity: 0.14, stroke: 'none' }
                        : { x: 0, y: 0, width: 0, height: 0, fill: 'none', stroke: 'none' },
                    accent: { x: iInsetLeft, y: 12, width: sOutline ? 0 : 3, height: bGroup ? 18 : 32, fill: sColor, stroke: 'none' },
                    badge: { x: 12 + iInsetLeft, y: bGroup ? 8 : 14, width: 26, height: 26, rx: 7, fill: sColor, fillOpacity: 0.1, stroke: 'none' },
                    iconBox: { x: 12 + iInsetLeft, y: bGroup ? 8 : 14, width: 26, height: 26 },
                    iconWrap: { style: { width: '26px', height: '26px', display: 'flex', alignItems: 'center', justifyContent: 'center', color: sColor, fontSize: '13px' } },
                    icon: oIconAttrs,
                    title: {
                        refX: 0, refY: 0,
                        x: 46 + iInsetLeft, y: bGroup ? 14 : 15,
                        text: wrapText(oNode.name || oNode.alias, oRect.width - 58 - iInsetLeft - iInsetRight, bGroup ? 1 : 2, '600 12px ' + sFontFamily),
                        textAnchor: 'start', textVerticalAnchor: 'top', lineHeight: 15,
                        fontSize: 12, fontWeight: 600, fill: '#1e293b'
                    },
                    caption: {
                        refX: 0, refY: 0,
                        x: bGroup ? oRect.width - 14 : 46 + iInsetLeft, y: bGroup ? 21 : (bShowDescription ? 44 : 50),
                        text: String(sType || ''), textAnchor: bGroup ? 'end' : 'start', textVerticalAnchor: 'middle',
                        fontSize: 9, letterSpacing: 0.3, fill: '#94a3b8'
                    },
                    description: {
                        refX: 0, refY: 0,
                        x: 14 + iInsetLeft, y: 56, text: bShowDescription ? wrapText(oNode.description, oRect.width - 28 - iInsetLeft - iInsetRight, 2, '10px ' + sFontFamily) : '',
                        textAnchor: 'start', textVerticalAnchor: 'top', lineHeight: 13,
                        fontSize: 10, fill: '#64748b'
                    }
                },
                ports: this._buildPorts(oNode, oRect, sColor, sFontFamily)
            };
        },


        /**
         * Adds a tooltip with name, alias and description to every port of a rendered node
         * 
         * @param {object} oNode
         * @param {SVGElement} domNode
         */
        _renderPortTooltips: function (oNode, domNode) {
            var oT = this._t;
            var oPorts = {};
            connectorsOf(oNode).forEach(function (oPort) { oPorts[oPort.alias] = oPort; });
            domNode.querySelectorAll('[port]').forEach(function (domMagnet) {
                var oPort = oPorts[parsePortId(domMagnet.getAttribute('port'))[1]];
                var domPort = domMagnet.closest('.x6-port') || domMagnet;
                if (!oPort || domPort.querySelector(':scope > title')) {
                    return;
                }
                var aLines = [oPort.name || oPort.alias, oT.ALIAS + ': ' + oPort.alias];
                if (oPort.description) {
                    aLines.push(oPort.description);
                }
                var domTitle = document.createElementNS('http://www.w3.org/2000/svg', 'title');
                domTitle.textContent = aLines.join('\n');
                domPort.insertBefore(domTitle, domPort.firstChild);
            });
        },

        /**
         * Returns the router of an edge: edges at gates leave and enter them on the correct side of the group border
         * 
         * @param {object} oEdge
         * @return {object}
         */
        _buildEdgeRouter: function (oEdge) {
            var oEditor = this;
            var oOpposite = { left: 'right', right: 'left', top: 'bottom', bottom: 'top' };
            var getDirections = function (sNodeAlias, sPortAlias, sRole) {
                var oGate = oEditor._findGate(oEditor._findNode(sNodeAlias), sPortAlias);
                if (!oGate) {
                    return null;
                }
                var sSide = portSide(oGate);
                return [oEditor._isInnerGateEnd(sNodeAlias, sPortAlias, sRole) ? oOpposite[sSide] : sSide];
            };
            var aStart = getDirections(oEdge.from_node_alias, oEdge.from_port_alias, 'source');
            var aEnd = getDirections(oEdge.to_node_alias, oEdge.to_port_alias, 'target');
            if (!aStart && !aEnd) {
                return this._router;
            }
            var oArgs = Object.assign({}, this._router.args);
            if (aStart) {
                oArgs.startDirections = aStart;
            }
            if (aEnd) {
                oArgs.endDirections = aEnd;
            }
            return { name: this._router.name, args: oArgs };
        },

        /**
         * Builds the label of an edge: its name (wrapped to two lines at most) and its icon in a small bubble
         * 
         * Icons are drawn as SVG text or image (not HTML), so they are included in PNG exports too. Icons, that
         * the icon font of the facade does not know (e.g. from other icon sets), are replaced by a default icon.
         * 
         * @param {object} oEdge
         * @return {object[]}
         */
        _buildEdgeLabels: function (oEdge) {
            var sFontFamily = window.getComputedStyle(this._dom.root).fontFamily || 'sans-serif';
            var sFont = '10px ' + sFontFamily;
            var sText = oEdge.name ? wrapText(oEdge.name, EDGE_LABEL_MAX_WIDTH, 2, sFont) : '';
            if (!sText && !oEdge.icon) {
                return [];
            }
            if (!oEdge.icon) {
                return [{
                    position: { distance: 0.5 },
                    attrs: {
                        label: { text: sText, fontSize: 10, fill: '#475569', lineHeight: EDGE_LABEL_LINE_HEIGHT },
                        body: { fill: '#fff', stroke: '#e2e8f0', strokeWidth: 1, rx: 4, ry: 4 }
                    }
                }];
            }
            var aLines = sText ? sText.split('\n') : [];
            var fTextWidth = 0;
            aLines.forEach(function (sLine) { fTextWidth = Math.max(fTextWidth, measureText(sLine, sFont)); });
            var iGap = sText ? 5 : 0;
            var iPad = 4;
            var fWidth = EDGE_ICON_SIZE + iGap + fTextWidth;
            var fHeight = Math.max(EDGE_ICON_SIZE, aLines.length * EDGE_LABEL_LINE_HEIGHT);
            var fLeft = -fWidth / 2;
            var sColor = this._resolveColor(oEdge.color) || COLOR_EDGE;
            var oGlyphAttrs = { text: '' };
            var oSvgAttrs = { href: '', width: 0, height: 0 };
            var iIconSize = EDGE_ICON_SIZE - 6;
            if (isSvgIcon(oEdge.icon, oEdge.icon_set)) {
                oSvgAttrs = { href: svgImageUrl(oEdge.icon, '#ffffff'), x: fLeft + 3, y: -iIconSize / 2, width: iIconSize, height: iIconSize };
            } else {
                // Icons of other icon sets (e.g. `sap-icon://...`) cannot be drawn with the icon font of the facade
                var oGlyph = this._getIconGlyph(oEdge.icon.indexOf('://') === -1 ? oEdge.icon : EDGE_ICON_DEFAULT);
                if (oGlyph.char === '\u2022') {
                    oGlyph = this._getIconGlyph(EDGE_ICON_DEFAULT);
                }
                oGlyphAttrs = {
                    text: oGlyph.char, x: fLeft + EDGE_ICON_SIZE / 2, y: 0, textAnchor: 'middle', textVerticalAnchor: 'middle',
                    fontFamily: oGlyph.family, fontWeight: oGlyph.weight, fontSize: iIconSize, fill: '#ffffff'
                };
            }
            return [{
                markup: [
                    { tagName: 'rect', selector: 'body' },
                    { tagName: 'circle', selector: 'bubble' },
                    { tagName: 'text', selector: 'glyph' },
                    { tagName: 'image', selector: 'svg' },
                    { tagName: 'text', selector: 'label' }
                ],
                position: { distance: 0.5 },
                attrs: {
                    // Reset the defaults of X6 for labels, that size the body by the text
                    rect: { ref: null, refWidth: null, refHeight: null, refX: null, refY: null },
                    text: { textAnchor: null, textVerticalAnchor: null },
                    body: { 
                        x: fLeft - iPad, y: -fHeight / 2 - 2, width: fWidth + (sText ? 2 * iPad : iPad), height: fHeight + 4, 
                        rx: 4, ry: 4, fill: sText ? '#fff' : 'none', stroke: sText ? '#e2e8f0' : 'none', strokeWidth: 1 
                    },
                    bubble: { cx: fLeft + EDGE_ICON_SIZE / 2, cy: 0, r: EDGE_ICON_SIZE / 2, fill: sColor, stroke: 'none' },
                    glyph: Object.assign({ pointerEvents: 'none' }, oGlyphAttrs),
                    svg: Object.assign({ pointerEvents: 'none' }, oSvgAttrs),
                    label: {
                        text: sText, x: fLeft + EDGE_ICON_SIZE + iGap, y: 0, textAnchor: 'start', textVerticalAnchor: 'middle',
                        fontSize: 10, fill: '#475569', lineHeight: EDGE_LABEL_LINE_HEIGHT, pointerEvents: 'none'
                    }
                }
            }];
        },

        /**
         * Moves overlapping parts of automatically routed edges to parallel lanes (layout rule `avoid_edge_overlaps`)
         * 
         * The new routes are only applied to the canvas - they are not part of the graph model. Edges with manual
         * waypoints keep their routes. When a node is dragged, the regular routing is restored (see
         * `_restoreEdgeRoutes()`) and the next rendering spreads the edges again.
         */
        _avoidEdgeOverlaps: function () {
            var oEditor = this;
            this._nudgedEdges = {};
            if (!layoutRulesOf(this._graphModel).avoid_edge_overlaps) {
                return;
            }
            var aCells = [];
            var aRoutes = [];
            this._graphModel.edges.forEach(function (oEdge) {
                var oCell = oEditor._x6.getCellById(oEdge._id);
                var oView = oCell ? oEditor._x6.findViewByCell(oCell) : null;
                if (!oView || !oView.sourcePoint || !oView.targetPoint) {
                    return;
                }
                aCells.push(oCell);
                aRoutes.push({
                    points: [oView.sourcePoint].concat(oView.routePoints || [], [oView.targetPoint]).map(function (oPt) { return { x: oPt.x, y: oPt.y }; }),
                    fixed: oCell.getVertices().length > 0
                });
            });
            nudgeRoutes(aRoutes, EDGE_LANE_SPACING).forEach(function (aPoints, iIdx) {
                if (aPoints === null) {
                    return;
                }
                var oCell = aCells[iIdx];
                oEditor._nudgedEdges[oCell.id] = oCell.getRouter();
                // The points are the complete route already - no further routing needed
                oCell.setRouter({ name: 'normal' });
                oCell.setVertices(aPoints.slice(1, -1));
            });
            this._placeEdgeLabels();
        },

        /**
         * Moves edge labels along their edges, so they do not cover other labels or nodes
         * 
         * Tries positions around the middle of each edge and takes the first free one (or the one with the least
         * overlap). Edges are processed from short to long as short edges have less room for their labels.
         */
        _placeEdgeLabels: function () {
            var oEditor = this;
            var RATIOS = [0.5, 0.4, 0.6, 0.3, 0.7, 0.2, 0.8, 0.15, 0.85];
            var aTaken = this._x6.getNodes().map(function (oNode) { return oNode.getBBox(); });
            var overlap = function (oA, oB) {
                var fW = Math.min(oA.x + oA.width, oB.x + oB.width) - Math.max(oA.x, oB.x);
                var fH = Math.min(oA.y + oA.height, oB.y + oB.height) - Math.max(oA.y, oB.y);
                return fW > 0 && fH > 0 ? fW * fH : 0;
            };
            var aItems = [];
            this._graphModel.edges.forEach(function (oEdge) {
                var oCell = oEditor._x6.getCellById(oEdge._id);
                var oView = oCell && oCell.getLabels().length > 0 ? oEditor._x6.findViewByCell(oCell) : null;
                // Edges with manual waypoints keep their labels where they are
                if (oView && !(isPlainObject(oEdge.diagram) && (oEdge.diagram.vertices || []).length > 0)) {
                    aItems.push({ cell: oCell, view: oView, size: estimateEdgeLabelSize(oEdge), length: oView.getConnectionLength() || 0 });
                }
            });
            aItems.sort(function (oA, oB) { return oA.length - oB.length; });
            aItems.forEach(function (oItem) {
                var oBest = null;
                RATIOS.some(function (fRatio) {
                    var oPt = oItem.view.getPointAtRatio(fRatio);
                    if (!oPt) {
                        return false;
                    }
                    var oRect = { x: oPt.x - oItem.size.width / 2, y: oPt.y - oItem.size.height / 2, width: oItem.size.width, height: oItem.size.height };
                    var fOverlap = aTaken.reduce(function (fSum, oTaken) { return fSum + overlap(oRect, oTaken); }, 0);
                    if (oBest === null || fOverlap < oBest.overlap) {
                        oBest = { ratio: fRatio, rect: oRect, overlap: fOverlap };
                    }
                    return fOverlap === 0;
                });
                if (oBest) {
                    aTaken.push(oBest.rect);
                    if (oBest.ratio !== 0.5) {
                        oItem.cell.prop('labels/0/position/distance', oBest.ratio);
                    }
                }
            });
        },

        /**
         * Restores the regular routing of edges spread by `_avoidEdgeOverlaps()` - e.g. while dragging nodes
         */
        _restoreEdgeRoutes: function () {
            var oEditor = this;
            var oNudged = this._nudgedEdges || {};
            this._nudgedEdges = {};
            Object.keys(oNudged).forEach(function (sId) {
                var oCell = oEditor._x6.getCellById(sId);
                if (oCell) {
                    oCell.setVertices([]);
                    oCell.setRouter(oNudged[sId]);
                }
            });
        },

        /**
         * Adds a tooltip with the full name, the description and the action to every edge of the canvas
         */
        _renderEdgeTooltips: function () {
            var oEditor = this;
            var oT = this._t;
            this._graphModel.edges.forEach(function (oEdge) {
                var oCell = oEditor._x6.getCellById(oEdge._id);
                var oView = oCell ? oEditor._x6.findViewByCell(oCell) : null;
                var aLines = [];
                if (oEdge.name) {
                    aLines.push(oEdge.name);
                }
                if (oEdge.description && oEdge.description !== oEdge.name) {
                    aLines.push(oEdge.description);
                }
                if (oEdge.action_alias) {
                    aLines.push(oT.ACTION + ': ' + oEdge.action_alias);
                }
                if (!oView || aLines.length === 0) {
                    return;
                }
                var domTitle = document.createElementNS('http://www.w3.org/2000/svg', 'title');
                domTitle.textContent = aLines.join('\n');
                oView.container.appendChild(domTitle);
            });
        },

        _buildEdgeCell: function (oEdge) {
            var aVertices = ((isPlainObject(oEdge.diagram) && oEdge.diagram.vertices) || []).map(function (oPoint) { return { x: oPoint.x, y: oPoint.y }; });
            var sLine = oEdge.line || 'solid';
            var oCell = {
                id: oEdge._id,
                shape: 'edge',
                zIndex: 50,
                source: { cell: nodeCellId(oEdge.from_node_alias), port: this._edgePortId(oEdge.from_node_alias, oEdge.from_port_alias, 'source') },
                target: { cell: nodeCellId(oEdge.to_node_alias), port: this._edgePortId(oEdge.to_node_alias, oEdge.to_port_alias, 'target') },
                vertices: aVertices,
                router: aVertices.length > 0 ? { name: 'orth' } : this._buildEdgeRouter(oEdge),
                connector: { name: 'rounded', args: { radius: 10 } },
                attrs: {
                    line: {
                        stroke: this._resolveColor(oEdge.color) || COLOR_EDGE, strokeWidth: 1.8,
                        strokeDasharray: sLine === 'dotted' ? '2 5' : (sLine === 'dashed' ? '7 5' : ''),
                        targetMarker: { name: 'block', width: 8, height: 6 }
                    }
                },
                labels: this._buildEdgeLabels(oEdge)
            };
            // Edges end at the boundary of gate bubbles instead of covering their icons
            if (this._findGate(this._findNode(oEdge.from_node_alias), oEdge.from_port_alias)) {
                oCell.source.connectionPoint = { name: 'boundary' };
            }
            if (this._findGate(this._findNode(oEdge.to_node_alias), oEdge.to_port_alias)) {
                oCell.target.connectionPoint = { name: 'boundary' };
            }
            // Self-loops need some vertices to be visible
            if (oEdge.from_node_alias === oEdge.to_node_alias && aVertices.length === 0) {
                var oNodeCell = this._x6.getCellById(nodeCellId(oEdge.from_node_alias));
                if (oNodeCell) {
                    var oBBox = oNodeCell.getBBox();
                    oCell.vertices = [{ x: oBBox.x + oBBox.width + 40, y: oBBox.y - 30 }, { x: oBBox.x - 40, y: oBBox.y - 30 }];
                    oCell.router = { name: 'orth' };
                }
            }
            return oCell;
        },

        /**
         * Rebuilds the whole canvas from the model
         * 
         * @param {object[]} [aSelection] - elements to select after rendering
         */
        _render: function (aSelection) {
            var oEditor = this;
            var oGraph = this._x6;
            aSelection = aSelection || [];
            this._rendering = true;
            this._routingWarning = false;
            this._dropTarget = null;
            try {
                var oRects = this._computeRects();
                // Drop the old selection explicitly: the selection plugin compares cells by ID and would keep
                // the replaced cell objects selected (without highlighting the new ones) if IDs stay the same
                this._x6Selection.clean();
                var aNodeCells = this._graphModel.nodes.map(function (oNode) {
                    return oEditor._buildNodeCell(oNode, oRects[oNode.alias]);
                });
                var sFontFamily = window.getComputedStyle(this._dom.root).fontFamily || 'sans-serif';
                var aTethers = [];
                this._graphModel.nodes.forEach(function (oNode) {
                    var sNodeColor = oEditor._resolveColor(oNode.color) || (oEditor._isGroup(oNode) ? COLOR_GROUP : COLOR_DEFAULT);
                    var oImplCells = oEditor._buildImplicationCells(oNode, oRects[oNode.alias], sNodeColor, sFontFamily);
                    aNodeCells = aNodeCells.concat(oImplCells.nodes);
                    aTethers = aTethers.concat(oImplCells.edges);
                });
                // Remove the edges first: X6 complains about edges, whose nodes disappear before them
                oGraph.removeCells(oGraph.getEdges());
                oGraph.fromJSON({ cells: aNodeCells });
                this._graphModel.nodes.forEach(function (oNode) {
                    var oCell = oGraph.getCellById(nodeCellId(oNode.alias));
                    var oView = oCell ? oGraph.findViewByCell(oCell) : null;
                    if (oView) {
                        var domTitle = document.createElementNS('http://www.w3.org/2000/svg', 'title');
                        domTitle.textContent = (oNode.name || oNode.alias) + (oNode.description ? '\n' + oNode.description : '');
                        oView.container.appendChild(domTitle);
                        oEditor._renderPortTooltips(oNode, oView.container);
                    }
                    oEditor._renderNodeBusy(oNode.alias);
                    // Embed group members, so they move together with their group
                    if (oCell && oNode.group_parent_alias) {
                        var oParent = oGraph.getCellById(nodeCellId(oNode.group_parent_alias));
                        if (oParent) {
                            oParent.addChild(oCell);
                        }
                    }
                    // Implications move together with their node too
                    (oNode.implications || []).forEach(function (oImpl) {
                        var oImplCell = oCell && oImpl && oImpl.alias ? oGraph.getCellById(implicationCellId(oNode.alias, oImpl.alias)) : null;
                        if (oImplCell) {
                            oCell.addChild(oImplCell);
                        }
                    });
                    oEditor._renderImplicationTooltips(oNode);
                });
                aTethers.forEach(function (oTether) {
                    oGraph.addEdge(oTether);
                });
                this._graphModel.edges.forEach(function (oEdge) {
                    var oFrom = oGraph.getCellById(nodeCellId(oEdge.from_node_alias));
                    var oTo = oGraph.getCellById(nodeCellId(oEdge.to_node_alias));
                    // Edges to ports, that cannot be drawn (e.g. the inner side of a port without gate), are skipped
                    if (oFrom && oTo && oFrom.hasPort(oEditor._edgePortId(oEdge.from_node_alias, oEdge.from_port_alias, 'source')) && oTo.hasPort(oEditor._edgePortId(oEdge.to_node_alias, oEdge.to_port_alias, 'target'))) {
                        oGraph.addEdge(oEditor._buildEdgeCell(oEdge));
                    }
                });
                var aCells = aSelection.map(function (oSel) {
                    return oGraph.getCellById(oSel.kind === 'node' ? nodeCellId(oSel.key) : oSel.key);
                }).filter(Boolean);
                this._x6Selection.reset(aCells);
                // The resize handles of a selected group are created on click only - restore them after re-rendering
                var oTransform = oGraph.getPlugin('transform');
                if (oTransform) {
                    oTransform.clearWidgets();
                    var oSelected = aCells.length === 1 && aCells[0].isNode() ? aCells[0] : null;
                    if (oSelected && oSelected.getData() && oSelected.getData().group) {
                        oTransform.createWidget(oSelected);
                    }
                }
                this._dom.empty.hidden = this._graphModel.nodes.length > 0 || this.isReadOnly();
                this._dom.root.classList.toggle('exf-ne-no-library', !this._allows('add_nodes'));
                this._avoidEdgeOverlaps();
                this._renderEdgeTooltips();
            } finally {
                this._rendering = false;
            }
            this._syncSelectionFromGraph();
            this._renderStatus();
        },

        // ==================== Export ====================

        /**
         * Returns TRUE if the value looks like the exported model of a graph: an object with a list of nodes
         */
        _isGraphJson: function (oValue) {
            return isPlainObject(oValue) && Array.isArray(oValue.nodes) && (oValue.edges === undefined || Array.isArray(oValue.edges));
        },

        /**
         * Copies text to the clipboard - also in pages without secure context (plain HTTP), where the async API is missing
         * 
         * @param {string} sText
         * @return {Promise}
         */
        _copyText: function (sText) {
            if (navigator.clipboard && window.isSecureContext) {
                return navigator.clipboard.writeText(sText);
            }
            return new Promise(function (fnResolve, fnReject) {
                var domText = document.createElement('textarea');
                var bCopied = false;
                domText.value = sText;
                domText.style.cssText = 'position:fixed;top:0;left:0;opacity:0;';
                document.body.appendChild(domText);
                domText.select();
                try {
                    bCopied = document.execCommand('copy');
                } catch (e) {
                    bCopied = false;
                }
                domText.remove();
                return bCopied ? fnResolve() : fnReject(new Error('Clipboard not available'));
            });
        },

        _download: function (oBlob, sFileName) {
            var sUrl = URL.createObjectURL(oBlob);
            var domLink = document.createElement('a');
            domLink.href = sUrl;
            domLink.download = sFileName.replace(/[^a-z0-9_.-]/gi, '-');
            document.body.appendChild(domLink);
            domLink.click();
            domLink.remove();
            setTimeout(function () { URL.revokeObjectURL(sUrl); }, 1000);
        },

        _exportPng: function (sName) {
            var oEditor = this;
            var oGraph = this._x6;
            if (oGraph.getCells().length === 0) {
                return Promise.resolve();
            }
            var oBounds = this._dom.graph.querySelector('.x6-graph-svg-stage').getBBox();
            var oViewBox = { x: oBounds.x - 30, y: oBounds.y - 30, width: Math.ceil(oBounds.width + 60), height: Math.ceil(oBounds.height + 60) };
            var fScale = Math.min(2, 8192 / oViewBox.width, 8192 / oViewBox.height, Math.sqrt(32000000 / (oViewBox.width * oViewBox.height)));
            var iWidth = Math.max(1, Math.floor(oViewBox.width * fScale));
            var iHeight = Math.max(1, Math.floor(oViewBox.height * fScale));
            return new Promise(function (fnResolve) {
                oEditor._x6Export.toSVG(fnResolve, {
                    preserveDimensions: { width: iWidth, height: iHeight },
                    viewBox: oViewBox,
                    copyStyles: false,
                    serializeImages: false,
                    beforeSerialize: function (domSvg) {
                        // X6 clears the stage transform, but pan and zoom live on its parent
                        var domViewport = domSvg.querySelector('.x6-graph-svg-viewport');
                        if (domViewport) {
                            domViewport.removeAttribute('transform');
                        }
                        // HTML icons cannot be rendered into images without their fonts
                        domSvg.querySelectorAll('.x6-cell-tools, .x6-widget-selection, .x6-widget-snapline, foreignObject').forEach(function (domEl) { domEl.remove(); });
                    }
                });
            }).then(function (sSvg) {
                var sSvgUrl = URL.createObjectURL(new Blob([sSvg], { type: 'image/svg+xml;charset=utf-8' }));
                return new Promise(function (fnResolve, fnReject) {
                    var domImage = new Image();
                    domImage.onload = function () { fnResolve(domImage); };
                    domImage.onerror = function () { fnReject(new Error('Cannot render the diagram as image')); };
                    domImage.src = sSvgUrl;
                }).then(function (domImage) {
                    var domCanvas = document.createElement('canvas');
                    var oContext;
                    domCanvas.width = iWidth;
                    domCanvas.height = iHeight;
                    oContext = domCanvas.getContext('2d');
                    oContext.fillStyle = '#f8fafc';
                    oContext.fillRect(0, 0, iWidth, iHeight);
                    oContext.drawImage(domImage, 0, 0, iWidth, iHeight);
                    return new Promise(function (fnResolve, fnReject) {
                        domCanvas.toBlob(function (oBlob) { return oBlob ? fnResolve(oBlob) : fnReject(new Error('PNG encoding failed')); }, 'image/png');
                    });
                }).then(function (oBlob) {
                    URL.revokeObjectURL(sSvgUrl);
                    oEditor._download(oBlob, sName + '.png');
                }, function (oError) {
                    URL.revokeObjectURL(sSvgUrl);
                    throw oError;
                });
            });
        }
    };

    /**
     * Automatic layout via Dagre: arranges the members of every group (bottom-up) and then the top-level nodes
     */
    var exfNodeEditorLayout = {
        /**
         * Sets `diagram.x/y` of all nodes of the given graph model and removes manual edge waypoints
         * 
         * @param {object} oGraph
         * @param {string} [sDirection] - `LR` or `TB`
         * @return {object}
         */
        arrange: function (oGraph, sDirection) {
            var oDagre = oRoot.dagre;
            if (!oDagre) {
                throw new Error('Auto layout requires dagre (global "dagre")!');
            }
            var GraphClass = (oDagre.graphlib && oDagre.graphlib.Graph) || (oRoot.graphlib && oRoot.graphlib.Graph);
            var aNodes = oGraph.nodes || [];
            var aEdges = oGraph.edges || [];
            var oRules = layoutRulesOf(oGraph);
            var oByAlias = {};
            var oSizes = {};
            var oRelative = {};
            sDirection = (sDirection === 'TB' || sDirection === 'LR') ? sDirection : oRules.direction;
            // Main axis = direction of the flow, cross axis = across the flow
            var sMain = sDirection === 'TB' ? 'y' : 'x';
            var sCross = sDirection === 'TB' ? 'x' : 'y';
            var sMainSize = sDirection === 'TB' ? 'height' : 'width';
            var sCrossSize = sDirection === 'TB' ? 'width' : 'height';
            aNodes.forEach(function (oNode) { oByAlias[oNode.alias] = oNode; });
            var childrenOf = function (sParent) {
                return aNodes.filter(function (oNode) { return (oNode.group_parent_alias || null) === sParent; });
            };
            // Gates need a lane inside their group
            var lanesOf = function (sGroup) {
                var oGroup = oByAlias[sGroup];
                return { left: laneSize(oGroup, 'left'), right: laneSize(oGroup, 'right'), top: laneSize(oGroup, 'top'), bottom: laneSize(oGroup, 'bottom') };
            };
            // Returns the member of the scope, that contains the given node (or NULL if it is outside of the scope)
            var memberOf = function (sAlias, aScopeAliases) {
                var oNode = oByAlias[sAlias];
                var iGuard = 0;
                while (oNode && iGuard++ < 100) {
                    if (aScopeAliases.indexOf(oNode.alias) !== -1) {
                        return oNode.alias;
                    }
                    oNode = oNode.group_parent_alias ? oByAlias[oNode.group_parent_alias] : null;
                }
                return null;
            };
            var arrangeScope = function (sParent) {
                var aScope = childrenOf(sParent);
                var aScopeAliases = aScope.map(function (oNode) { return oNode.alias; });
                var oResult = { width: 0, height: 0 };
                aScope.forEach(function (oNode) {
                    var oDiagram = isPlainObject(oNode.diagram) ? oNode.diagram : {};
                    if (oNode.is_group && childrenOf(oNode.alias).length > 0) {
                        var oContent = arrangeScope(oNode.alias);
                        var oLanes = lanesOf(oNode.alias);
                        oSizes[oNode.alias] = {
                            width: Math.max(GROUP_MIN_WIDTH, oContent.width + 2 * GROUP_PADDING + oLanes.left + oLanes.right),
                            height: Math.max(GROUP_MIN_HEIGHT, oContent.height + 2 * GROUP_PADDING + GROUP_HEADER + oLanes.top + oLanes.bottom)
                        };
                    } else {
                        oSizes[oNode.alias] = {
                            width: oDiagram.width || (oNode.is_group ? GROUP_MIN_WIDTH : NODE_WIDTH),
                            height: oDiagram.height || (oNode.is_group ? GROUP_MIN_HEIGHT : NODE_HEIGHT)
                        };
                    }
                });
                if (aScope.length === 0) {
                    return oResult;
                }
                // Start and end nodes may get columns of their own at the beginning and the end of the flow
                var aFirst = oRules.start_nodes_first ? aScope.filter(function (oNode) { return oNode.shape === 'start'; }) : [];
                var aLast = oRules.end_nodes_last ? aScope.filter(function (oNode) { return oNode.shape === 'end' && aFirst.indexOf(oNode) === -1; }) : [];
                var aMiddle = aScope.filter(function (oNode) { return aFirst.indexOf(oNode) === -1 && aLast.indexOf(oNode) === -1; });
                if (aMiddle.length === 0) {
                    aFirst = [];
                    aLast = [];
                    aMiddle = aScope;
                }
                var aMiddleAliases = aMiddle.map(function (oNode) { return oNode.alias; });
                var oG = new GraphClass({ multigraph: true });
                oG.setGraph({ rankdir: sDirection, nodesep: oRules.node_spacing, ranksep: oRules.rank_spacing, edgesep: 40, marginx: 0, marginy: 0 });
                oG.setDefaultEdgeLabel(function () { return {}; });
                aMiddle.forEach(function (oNode) { oG.setNode(oNode.alias, { width: oSizes[oNode.alias].width, height: oSizes[oNode.alias].height }); });
                aEdges.forEach(function (oEdge, iIdx) {
                    // Project edges between members of different groups onto the members of this scope
                    var sFrom = memberOf(oEdge.from_node_alias, aMiddleAliases);
                    var sTo = memberOf(oEdge.to_node_alias, aMiddleAliases);
                    if (sFrom && sTo && sFrom !== sTo) {
                        // Reserve space for labels, so they do not cover nodes
                        oG.setEdge(sFrom, sTo, estimateEdgeLabelSize(oEdge), 'e' + iIdx);
                    }
                });
                oDagre.layout(oG);
                aMiddle.forEach(function (oNode) {
                    var oPos = oG.node(oNode.alias);
                    var oSize = oSizes[oNode.alias];
                    oRelative[oNode.alias] = { x: oPos.x - oSize.width / 2, y: oPos.y - oSize.height / 2 };
                });
                placeColumn(aFirst, -1, aScopeAliases, aMiddle);
                placeColumn(aLast, 1, aScopeAliases, aMiddle);
                // Columns before the flow have negative coordinates - move everything to 0/0
                var fMinX = Infinity;
                var fMinY = Infinity;
                aScope.forEach(function (oNode) {
                    fMinX = Math.min(fMinX, oRelative[oNode.alias].x);
                    fMinY = Math.min(fMinY, oRelative[oNode.alias].y);
                });
                aScope.forEach(function (oNode) {
                    var oRel = oRelative[oNode.alias];
                    var oSize = oSizes[oNode.alias];
                    oRel.x -= fMinX;
                    oRel.y -= fMinY;
                    oResult.width = Math.max(oResult.width, oRel.x + oSize.width);
                    oResult.height = Math.max(oResult.height, oRel.y + oSize.height);
                });
                return oResult;
            };
            /**
             * Places the given nodes in a column before (-1) or after (1) the arranged middle nodes of a scope
             * 
             * Each node is placed close to the nodes it is connected to without overlapping the other nodes of the column.
             */
            var placeColumn = function (aColumn, iSide, aScopeAliases, aMiddle) {
                if (aColumn.length === 0) {
                    return;
                }
                var fMin = Infinity;
                var fMax = -Infinity;
                var fCrossMin = Infinity;
                var fCrossMax = -Infinity;
                aMiddle.forEach(function (oNode) {
                    var oRel = oRelative[oNode.alias];
                    var oSize = oSizes[oNode.alias];
                    fMin = Math.min(fMin, oRel[sMain]);
                    fMax = Math.max(fMax, oRel[sMain] + oSize[sMainSize]);
                    fCrossMin = Math.min(fCrossMin, oRel[sCross]);
                    fCrossMax = Math.max(fCrossMax, oRel[sCross] + oSize[sCrossSize]);
                });
                var fColumnSize = 0;
                var fLabelSize = 0;
                var aItems = aColumn.map(function (oNode, iIdx) {
                    fColumnSize = Math.max(fColumnSize, oSizes[oNode.alias][sMainSize]);
                    var aCenters = [];
                    aEdges.forEach(function (oEdge) {
                        var sFrom = memberOf(oEdge.from_node_alias, aScopeAliases);
                        var sTo = memberOf(oEdge.to_node_alias, aScopeAliases);
                        var sOther = sFrom === oNode.alias ? sTo : (sTo === oNode.alias ? sFrom : null);
                        if (sOther && sOther !== oNode.alias) {
                            fLabelSize = Math.max(fLabelSize, estimateEdgeLabelSize(oEdge)[sMainSize] || 0);
                            if (aMiddle.indexOf(oByAlias[sOther]) !== -1) {
                                aCenters.push(oRelative[sOther][sCross] + oSizes[sOther][sCrossSize] / 2);
                            }
                        }
                    });
                    var fCenter = aCenters.length > 0
                        ? aCenters.reduce(function (fSum, fVal) { return fSum + fVal; }, 0) / aCenters.length
                        : (fCrossMin + fCrossMax) / 2;
                    return { node: oNode, center: fCenter, index: iIdx };
                });
                aItems.sort(function (oA, oB) { return (oA.center - oB.center) || (oA.index - oB.index); });
                var fGap = oRules.rank_spacing + fLabelSize;
                var fMainPos = iSide < 0 ? fMin - fGap - fColumnSize : fMax + fGap;
                var fPrevEnd = -Infinity;
                aItems.forEach(function (oItem) {
                    var oSize = oSizes[oItem.node.alias];
                    var fStart = Math.max(oItem.center - oSize[sCrossSize] / 2, fPrevEnd + oRules.node_spacing);
                    var oRel = {};
                    // Center the node in its column
                    oRel[sMain] = fMainPos + (fColumnSize - oSize[sMainSize]) / 2;
                    oRel[sCross] = fStart;
                    oRelative[oItem.node.alias] = oRel;
                    fPrevEnd = fStart + oSize[sCrossSize];
                });
            };
            // Convert relative positions to absolute ones top-down
            var place = function (sParent, fOriginX, fOriginY) {
                childrenOf(sParent).forEach(function (oNode) {
                    var oRel = oRelative[oNode.alias] || { x: 0, y: 0 };
                    var fX = snap(fOriginX + oRel.x);
                    var fY = snap(fOriginY + oRel.y);
                    oNode.diagram = Object.assign({}, isPlainObject(oNode.diagram) ? oNode.diagram : {}, { x: fX, y: fY });
                    if (oNode.is_group) {
                        // The layout defines the size of the group - it was calculated from its members
                        oNode.diagram.width = Math.round(oSizes[oNode.alias].width);
                        oNode.diagram.height = Math.round(oSizes[oNode.alias].height);
                    }
                    if (oNode.is_group) {
                        var oLanes = lanesOf(oNode.alias);
                        place(oNode.alias, fX + GROUP_PADDING + oLanes.left, fY + GROUP_PADDING + GROUP_HEADER + oLanes.top);
                    }
                });
            };
            arrangeScope(null);
            place(null, 40, 40);
            // Automatic routes replace manual waypoints
            aEdges.forEach(function (oEdge) {
                if (isPlainObject(oEdge.diagram)) {
                    delete oEdge.diagram.vertices;
                }
            });
            return oGraph;
        }
    };

    oRoot.exfNodeEditor = {
        /**
         * Creates an editor inside the given DOM element
         * 
         * @param {HTMLElement} domHost
         * @param {object} oOptions
         * @return {NodeEditor}
         */
        create: function (domHost, oOptions) {
            return new NodeEditor(domHost, oOptions);
        },
        layout: exfNodeEditorLayout,
        nudgeRoutes: nudgeRoutes,
        translations: DEFAULT_TRANSLATIONS
    };
}(typeof globalThis !== 'undefined' ? globalThis : window));