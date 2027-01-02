/*
 * Generic workflow storage: workflows (node graphs), their nodes and edges.
 *
 * - exf_workflow: one row per workflow version. Alias + version are unique
 *   within an app.
 * - exf_workflow_node: nodes of a workflow. The node alias is the in-graph id
 *   and must be unique within the workflow. Group membership is stored as the
 *   alias of the parent node.
 * - exf_workflow_edge: edges connecting ports of two nodes. Edges also
 *   reference their workflow directly to simplify loading and exporting.
 *
 * Diagram coordinates are kept in diagram_uxon separately from config_uxon.
 *
 * @author Andrej Kabachnik
 */
-- UP

-- Workflow head: one row per workflow version
IF OBJECT_ID('dbo.exf_workflow', 'U') IS NULL
CREATE TABLE dbo.exf_workflow (
    oid binary(16) NOT NULL,
    created_on datetime NOT NULL,
    modified_on datetime NOT NULL,
    created_by_user_oid binary(16) NOT NULL,
    modified_by_user_oid binary(16) NOT NULL,
    name nvarchar(100) NOT NULL,
    description nvarchar(1000),
    alias nvarchar(100) NOT NULL,
    app_oid binary(16),
    version nvarchar(50) NOT NULL CONSTRAINT DF_exf_workflow_version DEFAULT '1.0',
    prototype_path nvarchar(200) NOT NULL,
    config_uxon nvarchar(max),
    CONSTRAINT PK_exf_workflow PRIMARY KEY CLUSTERED (oid),
    CONSTRAINT UQ_exf_workflow_alias_version UNIQUE (app_oid, alias, version),
    CONSTRAINT FK_exf_workflow_app FOREIGN KEY (app_oid) REFERENCES exf_app (oid)
);

-- Nodes of a workflow
IF OBJECT_ID('dbo.exf_workflow_node', 'U') IS NULL
CREATE TABLE dbo.exf_workflow_node (
    oid binary(16) NOT NULL,
    created_on datetime NOT NULL,
    modified_on datetime NOT NULL,
    created_by_user_oid binary(16) NOT NULL,
    modified_by_user_oid binary(16) NOT NULL,
    workflow_oid binary(16) NOT NULL,
    name nvarchar(100) NOT NULL,
    description nvarchar(1000),
    alias nvarchar(100) NOT NULL,
    parent_alias nvarchar(100),
    prototype_path nvarchar(200) NOT NULL,
    config_uxon nvarchar(max),
    diagram_uxon nvarchar(max),
    CONSTRAINT PK_exf_workflow_node PRIMARY KEY CLUSTERED (oid),
    CONSTRAINT UQ_exf_workflow_node_alias UNIQUE (workflow_oid, alias),
    CONSTRAINT FK_exf_workflow_node_workflow FOREIGN KEY (workflow_oid) REFERENCES exf_workflow (oid)
);

-- Edges connecting ports of two nodes of the same workflow
IF OBJECT_ID('dbo.exf_workflow_edge', 'U') IS NULL
CREATE TABLE dbo.exf_workflow_edge (
    oid binary(16) NOT NULL,
    created_on datetime NOT NULL,
    modified_on datetime NOT NULL,
    created_by_user_oid binary(16) NOT NULL,
    modified_by_user_oid binary(16) NOT NULL,
    workflow_oid binary(16) NOT NULL,
    name nvarchar(100),
    description nvarchar(1000),
    from_node_oid binary(16) NOT NULL,
    from_port_alias nvarchar(100) NOT NULL,
    to_node_oid binary(16) NOT NULL,
    to_port_alias nvarchar(100) NOT NULL,
    prototype_path nvarchar(200) NOT NULL,
    config_uxon nvarchar(max),
    diagram_uxon nvarchar(max),
    CONSTRAINT PK_exf_workflow_edge PRIMARY KEY CLUSTERED (oid),
    CONSTRAINT FK_exf_workflow_edge_workflow FOREIGN KEY (workflow_oid) REFERENCES exf_workflow (oid),
    CONSTRAINT FK_exf_workflow_edge_from_node FOREIGN KEY (from_node_oid) REFERENCES exf_workflow_node (oid),
    CONSTRAINT FK_exf_workflow_edge_to_node FOREIGN KEY (to_node_oid) REFERENCES exf_workflow_node (oid)
);

-- Indexes for the node references of edges
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IDX_exf_workflow_edge_from_node')
CREATE INDEX IDX_exf_workflow_edge_from_node ON dbo.exf_workflow_edge (from_node_oid);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = 'IDX_exf_workflow_edge_to_node')
CREATE INDEX IDX_exf_workflow_edge_to_node ON dbo.exf_workflow_edge (to_node_oid);

-- DOWN
-- Do not drop the workflow tables automatically to avoid losing workflows!
