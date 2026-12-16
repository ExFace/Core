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
CREATE TABLE IF NOT EXISTS exf_workflow (
    oid uuid NOT NULL,
    created_on timestamp NOT NULL,
    modified_on timestamp NOT NULL,
    created_by_user_oid uuid NOT NULL,
    modified_by_user_oid uuid NOT NULL,
    name varchar(100) NOT NULL,
    description varchar(1000),
    alias varchar(100) NOT NULL,
    app_oid uuid,
    version varchar(50) NOT NULL DEFAULT '1.0',
    prototype_path varchar(200) NOT NULL,
    config_uxon text,
    CONSTRAINT pk_exf_workflow PRIMARY KEY (oid),
    CONSTRAINT uq_exf_workflow_alias_version UNIQUE (app_oid, alias, version),
    CONSTRAINT fk_exf_workflow_app FOREIGN KEY (app_oid) REFERENCES exf_app (oid)
);

-- Nodes of a workflow
CREATE TABLE IF NOT EXISTS exf_workflow_node (
    oid uuid NOT NULL,
    created_on timestamp NOT NULL,
    modified_on timestamp NOT NULL,
    created_by_user_oid uuid NOT NULL,
    modified_by_user_oid uuid NOT NULL,
    workflow_oid uuid NOT NULL,
    name varchar(100) NOT NULL,
    description varchar(1000),
    alias varchar(100) NOT NULL,
    parent_alias varchar(100),
    prototype_path varchar(200) NOT NULL,
    config_uxon text,
    diagram_uxon text,
    CONSTRAINT pk_exf_workflow_node PRIMARY KEY (oid),
    CONSTRAINT uq_exf_workflow_node_alias UNIQUE (workflow_oid, alias),
    CONSTRAINT fk_exf_workflow_node_workflow FOREIGN KEY (workflow_oid) REFERENCES exf_workflow (oid)
);

-- Edges connecting ports of two nodes of the same workflow
CREATE TABLE IF NOT EXISTS exf_workflow_edge (
    oid uuid NOT NULL,
    created_on timestamp NOT NULL,
    modified_on timestamp NOT NULL,
    created_by_user_oid uuid NOT NULL,
    modified_by_user_oid uuid NOT NULL,
    workflow_oid uuid NOT NULL,
    name varchar(100),
    description varchar(1000),
    from_node_oid uuid NOT NULL,
    from_port_alias varchar(100) NOT NULL,
    to_node_oid uuid NOT NULL,
    to_port_alias varchar(100) NOT NULL,
    prototype_path varchar(200) NOT NULL,
    config_uxon text,
    diagram_uxon text,
    CONSTRAINT pk_exf_workflow_edge PRIMARY KEY (oid),
    CONSTRAINT fk_exf_workflow_edge_workflow FOREIGN KEY (workflow_oid) REFERENCES exf_workflow (oid),
    CONSTRAINT fk_exf_workflow_edge_from_node FOREIGN KEY (from_node_oid) REFERENCES exf_workflow_node (oid),
    CONSTRAINT fk_exf_workflow_edge_to_node FOREIGN KEY (to_node_oid) REFERENCES exf_workflow_node (oid)
);

-- Indexes for the node references of edges
CREATE INDEX IF NOT EXISTS idx_exf_workflow_edge_from_node ON exf_workflow_edge (from_node_oid);
CREATE INDEX IF NOT EXISTS idx_exf_workflow_edge_to_node ON exf_workflow_edge (to_node_oid);

-- DOWN
-- Do not drop the workflow tables automatically to avoid losing workflows!
