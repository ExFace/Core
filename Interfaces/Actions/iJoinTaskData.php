<?php
namespace exface\Core\Interfaces\Actions;

use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;

/**
 * Actions, that join task data into their result, must implement this interface
 * 
 * Task data is data sent with the task - e.g. unsaved rows of an editable widget. Editable widgets use this
 * interface to find their own rows in the merged result: they need to know, which columns identify a row 
 * in the join.
 *
 * @author Miriam Seitz
 *        
 */
interface iJoinTaskData
{
    /**
     * Returns the left key columns of the first join with the given task parameter as its data source
     * 
     * E.g. for a join with `"join_data_sheet": "[#~task:prefill#]"` and `join_on_columns` of
     * `[{"left": "REPORT", "right": "REPORT"}]` the result for `prefill` is `["REPORT"]`. Returns an empty
     * array if there is no such join or it has no key columns.
     * 
     * @param string $taskParam
     * @return string[]
     */
    public function getJoinKeysForTaskData(string $taskParam = AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA) : array;

    /**
     * Returns TRUE if the action has a join with the given task parameter as its data source
     * 
     * E.g. `TRUE` for `prefill` if there is a join with `"join_data_sheet": "[#~task:prefill#]"`. Editable 
     * widgets can be refreshed without losing unsaved changes in this case, because they send these changes
     * as `prefill` and the action merges them into its result.
     * 
     * @param string $taskParam
     * @return bool
     */
    public function isJoiningTaskData(string $taskParam = AbstractAjaxFacade::REQUEST_PARAM_PREFILL_DATA) : bool;
}
