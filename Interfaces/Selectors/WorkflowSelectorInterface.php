<?php
namespace exface\Core\Interfaces\Selectors;

/**
 * Interface for selectors of workflows and other node graphs in the generic workflow storage.
 * 
 * A workflow can be identified by 
 * - UID of its storage record (`exf_workflow`) - e.g. `0x11f1...`
 * - alias with namespace - e.g. `my.App.MyWorkflow`. The latest version will be used.
 * - alias with namespace and version or version constraint - e.g. `my.App.MyWorkflow:1.0` or `my.App.MyWorkflow:^1.0`
 * 
 * Workflows, that do not belong to an app, can be selected by their alias without namespace.
 * 
 * @author Andrej Kabachnik
 *
 */
interface WorkflowSelectorInterface extends AliasSelectorWithOptionalNamespaceInterface, UidSelectorInterface, VersionedSelectorInterface
{
    /**
     * Returns the alias with namespace without the version - e.g. `my.App.MyWorkflow`
     * 
     * @return string
     */
    public function getAliasWithNamespace() : string;
}
