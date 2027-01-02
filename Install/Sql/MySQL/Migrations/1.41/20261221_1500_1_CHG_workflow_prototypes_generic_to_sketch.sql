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
SET @nodes_ns = CONCAT('Nodes', CHAR(92), CHAR(92));

-- Prototypes of graphs
UPDATE `exf_workflow`
SET `prototype_path` = 'exface/core/Workflows/SketchGraph.php'
WHERE LOWER(`prototype_path`) = 'exface/core/workflows/genericnodegraph.php';

-- Prototypes of nodes
UPDATE `exf_workflow_node`
SET `prototype_path` = CASE LOWER(`prototype_path`)
    WHEN 'exface/core/workflows/nodes/genericnode.php' THEN 'exface/core/Workflows/Nodes/SketchNode.php'
    WHEN 'exface/core/workflows/nodes/genericgroupnode.php' THEN 'exface/core/Workflows/Nodes/SketchGroupNode.php'
    WHEN 'exface/core/workflows/nodes/genericloopnode.php' THEN 'exface/core/Workflows/Nodes/SketchLoopNode.php'
    WHEN 'exface/core/workflows/nodes/genericstartnode.php' THEN 'exface/core/Workflows/Nodes/SketchStartNode.php'
    WHEN 'exface/core/workflows/nodes/genericendnode.php' THEN 'exface/core/Workflows/Nodes/SketchEndNode.php'
END
WHERE LOWER(`prototype_path`) IN (
    'exface/core/workflows/nodes/genericnode.php',
    'exface/core/workflows/nodes/genericgroupnode.php',
    'exface/core/workflows/nodes/genericloopnode.php',
    'exface/core/workflows/nodes/genericstartnode.php',
    'exface/core/workflows/nodes/genericendnode.php'
);

-- Prototypes of edges
UPDATE `exf_workflow_edge`
SET `prototype_path` = 'exface/core/Workflows/Edges/SketchEdge.php'
WHERE LOWER(`prototype_path`) = 'exface/core/workflows/edges/genericedge.php';

-- Classes of nodes in the templates saved in the config of workflows
UPDATE `exf_workflow`
SET `config_uxon` = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`config_uxon`,
    CONCAT(@nodes_ns, 'GenericNode"'), CONCAT(@nodes_ns, 'SketchNode"')),
    CONCAT(@nodes_ns, 'GenericGroupNode"'), CONCAT(@nodes_ns, 'SketchGroupNode"')),
    CONCAT(@nodes_ns, 'GenericLoopNode"'), CONCAT(@nodes_ns, 'SketchLoopNode"')),
    CONCAT(@nodes_ns, 'GenericStartNode"'), CONCAT(@nodes_ns, 'SketchStartNode"')),
    CONCAT(@nodes_ns, 'GenericEndNode"'), CONCAT(@nodes_ns, 'SketchEndNode"'))
WHERE `config_uxon` LIKE '%Generic%Node%';

-- DOWN

SET @nodes_ns = CONCAT('Nodes', CHAR(92), CHAR(92));

-- Prototypes of graphs
UPDATE `exf_workflow`
SET `prototype_path` = 'exface/core/Workflows/GenericNodeGraph.php'
WHERE LOWER(`prototype_path`) = 'exface/core/workflows/sketchgraph.php';

-- Prototypes of nodes
UPDATE `exf_workflow_node`
SET `prototype_path` = CASE LOWER(`prototype_path`)
    WHEN 'exface/core/workflows/nodes/sketchnode.php' THEN 'exface/core/Workflows/Nodes/GenericNode.php'
    WHEN 'exface/core/workflows/nodes/sketchgroupnode.php' THEN 'exface/core/Workflows/Nodes/GenericGroupNode.php'
    WHEN 'exface/core/workflows/nodes/sketchloopnode.php' THEN 'exface/core/Workflows/Nodes/GenericLoopNode.php'
    WHEN 'exface/core/workflows/nodes/sketchstartnode.php' THEN 'exface/core/Workflows/Nodes/GenericStartNode.php'
    WHEN 'exface/core/workflows/nodes/sketchendnode.php' THEN 'exface/core/Workflows/Nodes/GenericEndNode.php'
END
WHERE LOWER(`prototype_path`) IN (
    'exface/core/workflows/nodes/sketchnode.php',
    'exface/core/workflows/nodes/sketchgroupnode.php',
    'exface/core/workflows/nodes/sketchloopnode.php',
    'exface/core/workflows/nodes/sketchstartnode.php',
    'exface/core/workflows/nodes/sketchendnode.php'
);

-- Prototypes of edges
UPDATE `exf_workflow_edge`
SET `prototype_path` = 'exface/core/Workflows/Edges/GenericEdge.php'
WHERE LOWER(`prototype_path`) = 'exface/core/workflows/edges/sketchedge.php';

-- Classes of nodes in the templates saved in the config of workflows
UPDATE `exf_workflow`
SET `config_uxon` = REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(`config_uxon`,
    CONCAT(@nodes_ns, 'SketchNode"'), CONCAT(@nodes_ns, 'GenericNode"')),
    CONCAT(@nodes_ns, 'SketchGroupNode"'), CONCAT(@nodes_ns, 'GenericGroupNode"')),
    CONCAT(@nodes_ns, 'SketchLoopNode"'), CONCAT(@nodes_ns, 'GenericLoopNode"')),
    CONCAT(@nodes_ns, 'SketchStartNode"'), CONCAT(@nodes_ns, 'GenericStartNode"')),
    CONCAT(@nodes_ns, 'SketchEndNode"'), CONCAT(@nodes_ns, 'GenericEndNode"'))
WHERE `config_uxon` LIKE '%Sketch%Node%';
