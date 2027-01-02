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
CREATE TABLE IF NOT EXISTS `exf_workflow` (
    `oid` binary(16) NOT NULL,
    `created_on` datetime NOT NULL,
    `modified_on` datetime NOT NULL,
    `created_by_user_oid` binary(16) NOT NULL,
    `modified_by_user_oid` binary(16) NOT NULL,
    `name` varchar(100) NOT NULL,
    `description` varchar(1000) DEFAULT NULL,
    `alias` varchar(100) NOT NULL,
    `app_oid` binary(16) DEFAULT NULL,
    `version` varchar(50) NOT NULL DEFAULT '1.0',
    `prototype_path` varchar(200) NOT NULL,
    `config_uxon` longtext DEFAULT NULL,
    PRIMARY KEY (`oid`),
    UNIQUE KEY `UQ_exf_workflow_alias_version` (`app_oid`, `alias`, `version`),
    CONSTRAINT `FK_exf_workflow_app` FOREIGN KEY (`app_oid`) REFERENCES `exf_app` (`oid`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

-- Nodes of a workflow
CREATE TABLE IF NOT EXISTS `exf_workflow_node` (
    `oid` binary(16) NOT NULL,
    `created_on` datetime NOT NULL,
    `modified_on` datetime NOT NULL,
    `created_by_user_oid` binary(16) NOT NULL,
    `modified_by_user_oid` binary(16) NOT NULL,
    `workflow_oid` binary(16) NOT NULL,
    `name` varchar(100) NOT NULL,
    `description` varchar(1000) DEFAULT NULL,
    `alias` varchar(100) NOT NULL,
    `parent_alias` varchar(100) DEFAULT NULL,
    `prototype_path` varchar(200) NOT NULL,
    `config_uxon` longtext DEFAULT NULL,
    `diagram_uxon` longtext DEFAULT NULL,
    PRIMARY KEY (`oid`),
    UNIQUE KEY `UQ_exf_workflow_node_alias` (`workflow_oid`, `alias`),
    CONSTRAINT `FK_exf_workflow_node_workflow` FOREIGN KEY (`workflow_oid`) REFERENCES `exf_workflow` (`oid`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

-- Edges connecting ports of two nodes of the same workflow
CREATE TABLE IF NOT EXISTS `exf_workflow_edge` (
    `oid` binary(16) NOT NULL,
    `created_on` datetime NOT NULL,
    `modified_on` datetime NOT NULL,
    `created_by_user_oid` binary(16) NOT NULL,
    `modified_by_user_oid` binary(16) NOT NULL,
    `workflow_oid` binary(16) NOT NULL,
    `name` varchar(100) DEFAULT NULL,
    `description` varchar(1000) DEFAULT NULL,
    `from_node_oid` binary(16) NOT NULL,
    `from_port_alias` varchar(100) NOT NULL,
    `to_node_oid` binary(16) NOT NULL,
    `to_port_alias` varchar(100) NOT NULL,
    `prototype_path` varchar(200) NOT NULL,
    `config_uxon` longtext DEFAULT NULL,
    `diagram_uxon` longtext DEFAULT NULL,
    PRIMARY KEY (`oid`),
    KEY `IDX_exf_workflow_edge_from_node` (`from_node_oid`),
    KEY `IDX_exf_workflow_edge_to_node` (`to_node_oid`),
    CONSTRAINT `FK_exf_workflow_edge_workflow` FOREIGN KEY (`workflow_oid`) REFERENCES `exf_workflow` (`oid`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `FK_exf_workflow_edge_from_node` FOREIGN KEY (`from_node_oid`) REFERENCES `exf_workflow_node` (`oid`) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT `FK_exf_workflow_edge_to_node` FOREIGN KEY (`to_node_oid`) REFERENCES `exf_workflow_node` (`oid`) ON DELETE RESTRICT ON UPDATE RESTRICT
) ENGINE=InnoDB;

-- DOWN
-- Do not drop the workflow tables automatically to avoid losing workflows!
