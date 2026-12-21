/*
 * Rename the Generic... prototypes of node graphs to Sketch...
 *
 * Prototypes for sketching workflows are now called Sketch... to tell them
 * apart from general purpose Generic... classes. Nodes and edges reference
 * their PHP prototypes by path relative to the vendor folder, while node
 * templates saved in the config of a workflow reference them by class name.
 *
 * - GenericNodeGraph becomes SketchGraph
 * - GenericNode, GenericGroupNode, GenericLoopNode, GenericStartNode and
 *   GenericEndNode become SketchNode, SketchGroupNode, SketchLoopNode,
 *   SketchStartNode and SketchEndNode
 * - GenericEdge becomes SketchEdge
 * - GenericWorkflow keeps its name
 *
 * @author Andrej Kabachnik
 */
-- UP

-- Class names in JSON are escaped, so a namespace separator is two backslashes
DECLARE @nodes_ns nvarchar(20) = CONCAT(N'Nodes', NCHAR(92), NCHAR(92));

-- Prototypes of graphs
UPDATE exf_workflow
SET prototype_path = N'exface/core/Workflows/SketchGraph.php'
WHERE LOWER(prototype_path) = N'exface/core/workflows/genericnodegraph.php';

-- Prototypes of nodes
UPDATE exf_workflow_node
SET prototype_path = CASE LOWER(prototype_path)
    WHEN N'exface/core/workflows/nodes/genericnode.php' THEN N'exface/core/Workflows/Nodes/SketchNode.php'
    WHEN N'exface/core/workflows/nodes/genericgroupnode.php' THEN N'exface/core/Workflows/Nodes/SketchGroupNode.php'
    WHEN N'exface/core/workflows/nodes/genericloopnode.php' THEN N'exface/core/Workflows/Nodes/SketchLoopNode.php'
    WHEN N'exface/core/workflows/nodes/genericstartnode.php' THEN N'exface/core/Workflows/Nodes/SketchStartNode.php'
    WHEN N'exface/core/workflows/nodes/genericendnode.php' THEN N'exface/core/Workflows/Nodes/SketchEndNode.php'
END
WHERE LOWER(prototype_path) IN (
    N'exface/core/workflows/nodes/genericnode.php',
    N'exface/core/workflows/nodes/genericgroupnode.php',
    N'exface/core/workflows/nodes/genericloopnode.php',
    N'exface/core/workflows/nodes/genericstartnode.php',
    N'exface/core/workflows/nodes/genericendnode.php'
);

-- Prototypes of edges
UPDATE exf_workflow_edge
SET prototype_path = N'exface/core/Workflows/Edges/SketchEdge.php'
WHERE LOWER(prototype_path) = N'exface/core/workflows/edges/genericedge.php';

-- Classes of nodes in the templates saved in the config of workflows
UPDATE exf_workflow
SET config_uxon = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(config_uxon,
    CONCAT(@nodes_ns, N'GenericNode"'), CONCAT(@nodes_ns, N'SketchNode"')),
    CONCAT(@nodes_ns, N'GenericGroupNode"'), CONCAT(@nodes_ns, N'SketchGroupNode"')),
    CONCAT(@nodes_ns, N'GenericLoopNode"'), CONCAT(@nodes_ns, N'SketchLoopNode"')),
    CONCAT(@nodes_ns, N'GenericStartNode"'), CONCAT(@nodes_ns, N'SketchStartNode"')),
    CONCAT(@nodes_ns, N'GenericEndNode"'), CONCAT(@nodes_ns, N'SketchEndNode"'))
WHERE config_uxon LIKE N'%Generic%Node%';

-- DOWN

DECLARE @nodes_ns nvarchar(20) = CONCAT(N'Nodes', NCHAR(92), NCHAR(92));

-- Prototypes of graphs
UPDATE exf_workflow
SET prototype_path = N'exface/core/Workflows/GenericNodeGraph.php'
WHERE LOWER(prototype_path) = N'exface/core/workflows/sketchgraph.php';

-- Prototypes of nodes
UPDATE exf_workflow_node
SET prototype_path = CASE LOWER(prototype_path)
    WHEN N'exface/core/workflows/nodes/sketchnode.php' THEN N'exface/core/Workflows/Nodes/GenericNode.php'
    WHEN N'exface/core/workflows/nodes/sketchgroupnode.php' THEN N'exface/core/Workflows/Nodes/GenericGroupNode.php'
    WHEN N'exface/core/workflows/nodes/sketchloopnode.php' THEN N'exface/core/Workflows/Nodes/GenericLoopNode.php'
    WHEN N'exface/core/workflows/nodes/sketchstartnode.php' THEN N'exface/core/Workflows/Nodes/GenericStartNode.php'
    WHEN N'exface/core/workflows/nodes/sketchendnode.php' THEN N'exface/core/Workflows/Nodes/GenericEndNode.php'
END
WHERE LOWER(prototype_path) IN (
    N'exface/core/workflows/nodes/sketchnode.php',
    N'exface/core/workflows/nodes/sketchgroupnode.php',
    N'exface/core/workflows/nodes/sketchloopnode.php',
    N'exface/core/workflows/nodes/sketchstartnode.php',
    N'exface/core/workflows/nodes/sketchendnode.php'
);

-- Prototypes of edges
UPDATE exf_workflow_edge
SET prototype_path = N'exface/core/Workflows/Edges/GenericEdge.php'
WHERE LOWER(prototype_path) = N'exface/core/workflows/edges/sketchedge.php';

-- Classes of nodes in the templates saved in the config of workflows
UPDATE exf_workflow
SET config_uxon = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(config_uxon,
    CONCAT(@nodes_ns, N'SketchNode"'), CONCAT(@nodes_ns, N'GenericNode"')),
    CONCAT(@nodes_ns, N'SketchGroupNode"'), CONCAT(@nodes_ns, N'GenericGroupNode"')),
    CONCAT(@nodes_ns, N'SketchLoopNode"'), CONCAT(@nodes_ns, N'GenericLoopNode"')),
    CONCAT(@nodes_ns, N'SketchStartNode"'), CONCAT(@nodes_ns, N'GenericStartNode"')),
    CONCAT(@nodes_ns, N'SketchEndNode"'), CONCAT(@nodes_ns, N'GenericEndNode"'))
WHERE config_uxon LIKE N'%Sketch%Node%';
