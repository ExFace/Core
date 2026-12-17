<?php
namespace exface\Core\Interfaces\DataSheets;

use exface\Core\CommonLogic\DataSheets\DataSheetJoinRules;
use exface\Core\CommonLogic\Model\ConditionGroup;
use exface\Core\Exceptions\DataSheets\DataNotFoundError;
use exface\Core\Exceptions\DataSheets\DataSheetRuntimeError;
use exface\Core\Interfaces\Debug\DataLogBookInterface;
use exface\Core\Interfaces\Model\ConditionGroupInterface;
use exface\Core\Interfaces\Model\MetaObjectInterface;
use exface\Core\Interfaces\iCanBeConvertedToUxon;
use exface\Core\Interfaces\WorkbenchDependantInterface;
use exface\Core\Interfaces\iCanBeCopied;
use exface\Core\Interfaces\DataSources\DataTransactionInterface;
use exface\Core\Exceptions\DataSheets\DataSheetColumnNotFoundError;
use exface\Core\Interfaces\Model\ConditionalExpressionInterface;
use exface\Core\Interfaces\iCanGenerateDebugWidgets;
use exface\Core\Interfaces\Model\MetaAttributeInterface;
use exface\Core\Interfaces\Model\ExpressionInterface;

/**
 * Internal data representation - a row-based table with filters, sorters, aggregators, etc.
 * 
 * ## Structure
 * 
 * rowIdx |Column1|Column2|Column3|
 *      0 | value | value | value | \
 *      1 | value | value | value | > data rows: each one is an assoc array(column=>value)
 *      2 | value | value | value | /
 *      3 | total | total | total | \
 *      4 | total | total | total | / total rows: each one is an assoc array(column=>value)
 *
 * Rows are numbered sequentially. Inserting a row at a certain position will shift row numbers
 * starting from that position. Similarly, removing a row, will also reindex all rows following
 * it!
 * 
 * ## Events
 * 
 * - OnBeforeReadDataEvent
 * - OnBeforeCreateDataEvent
 * - OnBeforeUpdateDataEvent
 * - OnBeforeReplaceDataEvent
 * - OnBeforeReadDeleteEvent
 * 
 * Are triggered BEFORE the corresponding operation an allow to modify data or prevent the operation.
 * 
 * - OnReadDataEvent
 * - OnCreateDataEvent
 * - OnUpdateDataEvent
 * - OnReplaceDataEvent
 * - OnReadDeleteEvent
 * 
 * Are triggered AFTER the operations but BEFORE the transactions are commited. The events allow to
 * modify the data or to throw an exception to prevent transaction commit.
 * 
 * These events are triggered before the commit because otherwise the transaction behavior would
 * be different depending on wether the transaction was passed from outside to the data methods or
 * started within them. Behaviors and other listeners cannot know, where the transaction came from,
 * so they will expect it to be cancellable at this point. In other words, an error in a behavior
 * on-update should prevent the update (transaction) regardless of whether it only contains this
 * single operation or a long chain of actions. It must be consistent! 
 * 
 * @author Andrej Kabachnik
 *
 */
interface DataSheetInterface extends WorkbenchDependantInterface, iCanBeCopied, iCanBeConvertedToUxon, iCanGenerateDebugWidgets
{

    /**
     * Appends an array of rows to the data sheet.
     * 
     * Each row must be an assotiative array [ column_id => value ].
     * 
     * Missing columns will be automatically created if $auto_add_columns is not set to FALSE. If 
     * $merge_uid_dublicates is TRUE, given rows with UIDs already present in the sheet, will overwrite 
     * old rows instead of being added at the end of the sheet.
     *
     * See `merge()` for more details on different approaches to combining data sheets.
     * 
     * @param array[] $rows
     * @param bool $merge_uid_dublicates
     * @param bool $auto_add_columns
     * @return DataSheetInterface
     */
    public function addRows(array $rows, bool $merge_uid_dublicates = false, bool $auto_add_columns = true) : DataSheetInterface;

    /**
     * Adds a new row to the data sheet.
     * 
     * The row must be a non-empty assotiative array [ column_id => value ].
     * 
     * Missing columns will be automatically created if $auto_add_columns is not set to FALSE. If 
     * $merge_uid_dublicates is TRUE, given rows with UIDs already present in the sheet, will overwrite 
     * old rows instead of being added at the end of the sheet.
     * 
     * NOTE: Rows are numbered sequentially. Inserting a row at a certain position will shift row numbers
     * starting from that position. Row numbers, that are out of the sequence will be ignored: e.g. if
     * you try to add a row at position 2 to an empty sheet, it will be added at position 0, becase 2 is 
     * not a valid sequential position in this case.
     *
     * See `merge()` for more details on different approaches to combining data sheets.
     * 
     * @param array $row
     * @param bool $merge_uid_dublicates
     * @param bool $auto_add_columns
     * @param int|null $position
     * @return DataSheetInterface
     */
    public function addRow(array $row, bool $merge_uid_dublicates = false, bool $auto_add_columns = true, int $position = null) : DataSheetInterface;

    /**
     * Updates selected cells of a row identified by its numeric row number.
     *
     * `$values` maps column expressions (or matching column names) to values. Only supplied cells are
     * changed; omitted cells keep their values, even with `$overwrite = TRUE`. Missing columns are
     * created if `$auto_add_columns` is TRUE; otherwise their values are ignored.
     *
     * If `$overwrite` is FALSE, a value is written only if its column was just added or the previous
     * cell value is empty according to the column's data type. This is a fill-empty-cells operation,
     * not a check whether the array key exists. With TRUE, supplied values overwrite even non-empty
     * cells, including when the supplied value itself is empty.
     *
     * No UID or join-key lookup is performed: the caller must select the correct row number.
     * Rows are not inserted or shifted. Use an existing row number for updates; a missing index can
     * create a sparse row through `setCellValue()`, so use `addRow()` to append or insert rows instead.
     * This changes in-memory values only; it does not write to the data source.
     *
     * See `merge()` for more details on different approaches to combining data sheets.
     *
     * @param int $rowNr Numeric row number, not a UID.
     * @param array<string,mixed> $values Column expressions or names mapped to their new values.
     * @param bool $auto_add_columns
     * @param bool $overwrite
     * @return DataSheetInterface
     */
    public function setRowValues(int $rowNr, array $values, bool $auto_add_columns = true, bool $overwrite = true) : DataSheetInterface;

    /**
     * Joins the other sheet into this one in place, retaining every left row.
     *
     * Translates positional arguments into DataSheetJoinRules and delegates to join().
     * With default rules, matched right cells
     * overwrite left cells and keys compare as case-insensitive strings (null equals empty string).
     * Without keys, rows are combined by index. Relation paths prefix right columns; aggregated
     * left keys support aggregateLike(). Explicit rules may customize matching and precedence,
     * including composite keys, but must retain join type left.
     *
     * See `merge()` for more details on different approaches to combining data sheets.
     *
     * @param DataSheetInterface      $otherSheet
     * @param string|null             $leftKeyColName
     * @param string|null             $rightKeyColName
     * @param string                  $relationPath
     * @param DataSheetJoinRules|null $joinRules
     * @return DataSheetInterface
     */
    public function joinLeft(
        DataSheetInterface $otherSheet,
        string $leftKeyColName = null,
        string $rightKeyColName = null,
        string $relationPath = '',
        DataSheetJoinRules $joinRules = null
    ) : DataSheetInterface;

    /**
     * Joins the right sheet into this one in place and returns this sheet.
     *
     * The right sheet is not modified. To preserve this sheet as well, call copy()->join().
     * Preserves this sheet's freshness stamp and data-source row counter, as joinLeft() does.
     * Columns receiving joined values are marked fresh; untouched columns keep their freshness.
     * The data-source counter is not the joined row count; use countRows() for the latter.
     *
     * Default rules preserve legacy key comparison and right-value precedence. Select
     * DataSheetJoinRules::createForEnrichment() to require the same object, normalize keys using the
     * left data types, compare case-sensitively, reject null matches and preserve original cells,
     * including nulls. Multiple matches produce multiple rows. Left, right and inner retention
     * are supported; right retention through a relation path is rejected.
     *
     * @param DataSheetInterface $rightSheet
     * @param DataSheetJoinRules $rules
     * @return DataSheetInterface
     */
    public function join(DataSheetInterface $rightSheet, DataSheetJoinRules $rules) : DataSheetInterface;

    /**
     * Replaces values of this sheet with values in same columns of the other sheet for every row.
     * 
     * Both sheets must have a compatible number of rows:
     * - If this sheet has no rows, it will get as many rows from as there are in the other sheet
     * - If both sheets have the same number of rows, values will be copied per row
     * - Otherwise there will be an error.
     * 
     * **IMPORTANT:** row UIDs are also overwritten! On the one hand, this allows to use this method on data
     * sheets without UID columns, but on the other hand partial imports (if the "other" sheet does not have all the
     * columns of this sheet) will probably produce broken data if row order differs between the sheets.
     * 
     * This method will not add any column to this sheet. It will only replace values of existing columns. In case this 
     * sheet has columns, not present in the other sheet:
     * - calculated columns (formulas) will be recalculated based on the new state of the data
     * - other types columns will keep their values unchanged
     * 
     * If any of the imported columns are based on formulas, they will also be recalculated. However, you can
     * disable this via $calculateFormulas if you just need the values. This may have side effects though because
     * the columns will still be based on their formulas and will probably get recalculated with the next read
     * operation.
     *
     * See `merge()` for more details on different approaches to combining data sheets.
     * 
     * @param DataSheetInterface $other_sheet
     * @param bool $calculateFormulas
     * @return DataSheetInterface
     */
    public function importRows(DataSheetInterface $other_sheet, bool $calculateFormulas = true) : DataSheetInterface;

    /**
     * Returns the values a column of the data sheet as an array
     * 
     * If $include_totals is set to ture, the total rows will be appended to the data rows
     *
     * @param string $column_name
     * @param boolean $include_totals
     * @return array
     */
    public function getColumnValues(string $column_name, bool $include_totals = false) : array;

    /**
     * Overwrites all values of a data sheet column using a given array with values per row or
     * a single value, which will be replicated into each row.
     * Values for total rows can be specified
     * via $totals_values in the same manner. This is usefull when applying data functions to columns.
     * NOTE: if the data sheet does not contain a column with the given name, it will be added automatically.
     *
     * See `merge()` for more details on different approaches to combining data sheets.
     *
     * @param string $column_name
     * @param mixed|array $column_values
     * @param mixed|array|null $totals_values
     * @return DataSheetInterface
     */
    public function setColumnValues(string $column_name, $column_values, $totals_values = null) : DataSheetInterface;

    /**
     * 
     * @param string $column_name
     * @param int $row_number
     * @return mixed|NULL
     */
    public function getCellValue(string $column_name, int $row_number);

    /**
     * Overwrites the value of a cell in a given column identified by the row index
     * 
     * See `merge()` for more details on different approaches to combining data sheets.
     *
     * @param string $column_name
     * @param int $row_number
     * @param mixed $value
     * @return DataSheetInterface
     */
    public function setCellValue(string $column_name, int $row_number, $value) : DataSheetInterface;

    /**
     * 
     * @param string $column_name
     * @param int $row_number
     * @return mixed|NULL
     */
    public function getTotalValue(string $column_name, int $row_number);

    /**
     * Populates the data sheet with actual data from the respecitve data sources.
     * Returns the number of rows created in the sheet.
     *
     * @param int|null $offset
     * @param int|null $limit
     * 
     * @triggers \exface\Core\Events\DataSheet\OnBeforeReadDataEvent
     * @triggers \exface\Core\Events\DataSheet\OnReadDataEvent
     * 
     * @return int
     */
    public function dataRead(int $limit = null, int $offset = null) : int;
    
    /**
     * Performs a count operation on the data source to get fresh information about
     * how many rows would match the filters and aggregations of this data sheet.
     * 
     * Returns NULL if the data source cannot count at current conditions. The data
     * sources may distinguish between counting errors an silently refusing to count
     * in order to enable dynamic pagination.
     * 
     * Avoid calling dataCount() explicitly!!! Some data sources like large SQL tables 
     * or OLAP cubes in general have very poor counting performance. Instead use
     * countRowsInDataSource() and let the syste decide if a count operation is
     * really required!
     *  
     * @return int|NULL
     */
    public function dataCount() : ?int;

    /**
     * Estimates how long a full read of this sheet would take by timing a small sample read.
     * 
     * Reads `$sampleSize` rows (on an internal copy, leaving this sheet untouched), measures the
     * duration and extrapolates it linearly to the total number of matching rows:
     * `estimate = sampleDuration * totalRows / sampleSize`. This allows aborting operations that
     * would obviously run into a timeout before doing the expensive full read.
     * 
     * Returns the estimated duration in seconds, or NULL if no meaningful estimate is possible
     * (i.e. the data source cannot count the total number of rows). If the sample already contains
     * all matching rows, the measured sample duration is returned as the estimate.
     * 
     * NOTE: this calls dataCount() internally, so the same performance caveats apply - avoid it for
     * data sources with poor counting performance (see dataCount()). Currently only SQL-based
     * sources are supported; for others NULL is returned (see the TODO in the implementation).
     * 
     * @param int $sampleSize
     * @return float|NULL
     */
    public function estimateReadDuration(int $sampleSize) : ?float;

    /**
     * 
     * @return int
     */
    public function countRows() : int;
    
    /**
     * Returns the total number of rows available in the data source matching
     * these sheet's filters and aggregations or NULL if not available.
     *
     * Will return NULL if the information is not available from the data source
     * or the data source was not read (e.g. the sheet was populated
     * programmatically)!
     * 
     * If you expect poor performance for count operations in the data source
     * (e.g. for OLAP sources), you can explicitly pervent this method 
     * from performing them by setting setAutoCount(false) for this sheet.
     * 
     * @see setAutoCount()
     *
     * @return int|NULL
     */
    public function countRowsInDataSource() : ?int;
    
    /**
     * Explicitly sets the counter for rows matching this sheet's filters, etc. available in the data source.
     * 
     * This method is usefull for custom-built data sheets or programmatic data sources.
     * 
     * @param int $count
     * @return DataSheetInterface
     */
    public function setCounterForRowsInDataSource(int $count) : DataSheetInterface;
    
    /**
     * Set to TRUE if you do not want the sheet to counting all rows matching it's filters in the 
     * data source when countRowsInDataSource() is called.
     * 
     * Some data sources automatically count available rows with every paged read operation, but
     * most do wait for count() to be called explicitly to improve reading performance. By
     * default, a data sheet will perform a count() automatically when countRowsInDataSource()
     * is called. If you suspect poor performance of a count (e.g. for OLAP sources), 
     * you can block this behavior by setAutoCount(false). In this case countRowsInDataSource() 
     * will return null.
     * 
     * Disabling this counter can significatly improve performance, but has negative effects on 
     * pagination - the total amount of pages cannot be determined anymore.
     * 
     * Note: This setting will not have any effect on data sources, that count rows with every 
     * read operation. 
     * 
     * Note: Even if autocount is disabled, you can still force the sheet to count rows in the
     * data source with dataCount()
     * 
     * @see countRowsInDataSource()
     * @see dataCount()
     * 
     * @param bool $trueOrFalse
     * @return DataSheetInterface
     */
    public function setAutoCount(bool $trueOrFalse) : DataSheetInterface;
    
    /**
     * Returns TRUE if the sheet will automatically perform a count() on it's data source when
     * countRowsInDataSource() is called and FALSE otherwise.
     * 
     * @see setAutoCount() for more details.
     * 
     * @return bool
     */
    public function getAutoCount() : bool;

    /**
     * Saves the values in this data sheet to the appropriate data sources.
     * By default id does an update, creating new rows only if the data
     * does not contain an object uid for the corresponding row.
     *
     * @param DataTransactionInterface|null $transaction            
     * @return integer
     */
    public function dataSave(DataTransactionInterface $transaction = null) : int;

    /**
     * Updates data sources of all objects in the data sheet with the current values.
     * Returns the number of data sets updated.
     * Setting $create_if_uid_not_found to TRUE will create new data entries for those rows of the data sheets, where the row UID
     * is currently not present in the data source.
     *
     * If no transaction is given, a new transaction will be created an committed at the end of this method
     * 
     * @param bool $create_if_uid_not_found            
     * @param DataTransactionInterface|null $transaction  
     *           
     * @triggers \exface\Core\Events\DataSheet\OnBeforeUpdateDataEvent
     * @triggers \exface\Core\Events\DataSheet\OnUpdateDataEvent
     *
     * @return int
     */
    public function dataUpdate(bool $create_if_uid_not_found = false, DataTransactionInterface $transaction = null) : int;

    /**
     * Replaces all rows matching current filters with data contained in this data sheet returning the number 
     * of rows changed in the data source.
     * 
     * Rows with matching UIDs are updated, new rows are created and those missing in the current data sheet 
     * will get deleted in the data source, unless $delete_missing_rows is set to FALSE.
     *
     * By default, the update operation will perform an update on all records matching the UIDs in this data sheet
     * - regardless of the filter. Thus, if replacing all attributes of an object, all attributes in the sheet 
     * will get updated - even if they currently belong to another object in the data source (thus they will get 
     * attached to the object we are replacing for). Set $update_by_uid_ignoring_filters to FALSE to use the filters 
     * in the update operation too. In the above example, this would mean that attributes, that currently belong to 
     * other objects will remain untouched although they are present in this sheet.
     * 
     * If no transaction is given, a new transaction will be created an committed at the end of this method
     *
     * @param DataTransactionInterface|null $transaction            
     * @param bool $delete_redundant_rows
     * @param bool $update_by_uid_ignoring_filters
     *             
     * @triggers \exface\Core\Events\DataSheet\OnBeforeReplaceDataEvent
     * @triggers \exface\Core\Events\DataSheet\OnReplaceDataEvent
     * 
     * @return int
     */
    public function dataReplaceByFilters(DataTransactionInterface $transaction = null, bool $delete_redundant_rows = true, bool $update_by_uid_ignoring_filters = true) : int;

    /**
     * Saves all values of the data sheets creating new data in the corresponding data sources.
     * By default rows with existing UID-values are updated.
     * This can be turned off, however by settin $update_if_uid_found to FALSE (e.g. if you want to explicitly set the UIDs for some reason).
     * Returns the number of data sets created.
     *
     * If no transaction is given, a new transaction will be created an committed at the end of this method
     *
     * @param bool $update_if_uid_found            
     * @param DataTransactionInterface|null $transaction  
     *           
     * @triggers \exface\Core\Events\DataSheet\OnBeforeCreateDataEvent
     * @triggers \exface\Core\Events\DataSheet\OnCreateDataEvent
     * 
     * @return int
     */
    public function dataCreate(bool $update_if_uid_found = true, DataTransactionInterface $transaction = null) : int;

    /**
     * Deletes all object loaded in the data sheet from the appropriate data sources.
     * Performes cascading deletes for all instances explicitly referencing the deleted objects
     *
     * If no transaction is given, a new transaction will be created an committed at the end of this method
     *
     * @param DataTransactionInterface|null $transaction
     * @param bool $cascading
     *          
     * @triggers \exface\Core\Events\DataSheet\OnBeforeDeleteDataEvent
     * @triggers \exface\Core\Events\DataSheet\OnDeleteDataEvent
     * 
     * @return int
     */
    public function dataDelete(DataTransactionInterface $transaction = null, bool $cascading = true) : int;

    /**
     *
     * @return DataSheetListInterface
     */
    public function getSubsheets() : DataSheetListInterface;

    /**
     * Returns an array of data sorters
     *
     * @return DataSorterListInterface|DataSorterInterface[]
     */
    public function getSorters() : DataSorterListInterface;

    /**
     * Returns TRUE if the data sheet has at least one sorter and FALSE otherwise
     *
     * @return bool
     */
    public function hasSorters() : bool;

    /**
     * Returns indexes (keys) of all rows
     * @return int[]
     */
    public function getRowIndexes() : array;

    /**
     * Returns multiple rows of the data sheet as an array of associative array (e.g.
     * [rownum => [col1 => val1, col2 => val2, ...] ])
     * By default returns all rows. Use the arguments to select only a range of rows.
     *
     * @param int $how_many            
     * @param int $offset            
     * @return array[]
     */
    public function getRows(int $how_many = 0, int $offset = 0) : array;

    /**
     * 
     * @param array $indexes
     * @return array[]
     */
    public function getRowsByIndex(array $indexes) : array;

    /**
     * Returns only those rows from the current sheet, that are not present in the other sheet provided.
     * 
     * Internally this method will compare the values of every column of this sheet with the column of the same
     * name in the provided other sheet:
     * - If both sheets have the column, the values are compared row-by-row
     * - If this column has columns not present in the other sheet, ALL rows will be considered different unless
     * `$ignoreEmptyCols` ist set to TRUE and the column is empty.
     * - If the other sheet a column, that is not part of this sheet, it will be ignored.
     *
     * This method is mainly useful to compare data sheets deemed to be identical - it compares
     * rows with the same row numbers.
     *
     * Columns, attributes or expressions can be excluded from the comparison via `$exclude` argument.
     * Differences in the corresponding columns will be ignored!
     * 
     *
     * @param DataSheetInterface $otherSheet
     * @param DataColumnInterface[]|MetaAttributeInterface[]|ExpressionInterface[]|string[] $exclude
     * @param bool $ignoreEmptyCols
     * @return array
     */
    public function getRowsDiff(DataSheetInterface $otherSheet, array $exclude = [], bool $ignoreEmptyCols = false) : array;

    /**
     * Returns the specified row as an associative array (e.g. [col1 => val1, col2 => val2, ...]).
     *
     * NOTE: Row indices do not have to be contiguous, nor do they have to start from 0.
     * If no row with the specified index exists, `null` is returned instead.
     *
     * @param int $row_number
     * @return array|null
     */
    public function getRow(int $row_number = 0) : ?array;

    /**
     * Returns the row with the lowest index in this datasheet ( if any).
     * 
     * @return array|null
     */
    public function getRowFirst() : ?array;

    /**
     * Returns the first row, that contains a given value in the specified column.
     * Returns NULL if no row matches.
     *
     * @param string $column_name            
     * @param mixed $value            
     * @throws DataSheetColumnNotFoundError
     * @return array|null
     */
    public function getRowByColumnValue(string $column_name, $value) : ?array;

    /**
     * Returns the rows containing column totals as assotiative arrays (similar to regular `getRows()`).
     * 
     * Each row contains only columns, that actually have totals (unless $onlyTotaledCols=false). Multiple total 
     * rows are returned if at least one column has multiple totals.
     * 
     * If the data sheet has no column totals, an empty array is returned.
     * 
     * @param bool $onlyTotaledCols
     * @return array [[ column_id => total value ], [ ... ], ...]
     */
    public function getTotalsRows(bool $onlyTotaledCols = true) : array;
    
    /**
     * Returns a specific totals row by index (starting with 0).
     * 
     * If the index is ommitted, the first totals row (with index 0) is returned.
     * 
     * By default, the totals
     * 
     * @param int $idx
     * @param bool $onlyTotaledCols
     * @return array|NULL
     */
    public function getTotalsRow(int $idx = 0, bool $onlyTotaledCols = true) : ?array;

    /**
     * Returns an array of DataColumns
     *
     * @return DataColumnInterface[]|DataColumnListInterface
     */
    public function getColumns() : DataColumnListInterface;

    /**
     * Returns the data sheet column containing the UID values of the main object or false if the data sheet does not contain that column
     *
     * @return DataColumnInterface|null
     */
    public function getUidColumn() : ?DataColumnInterface;
    
    /**
     * Returns TRUE if the sheet has a UID column optionally checking for non-empty values and FALSE otherwise.
     * 
     * hasUidColumn() will return TRUE even if the column is empty, while hasUidColumn(true) will only return TRUE
     * if the column has at least one non-empty value.
     * 
     * @param bool $checkValues
     * 
     * @return boolean
     */
    public function hasUidColumn(bool $checkValues = false) : bool;

    /**
     *
     * @return MetaObjectInterface
     */
    public function getMetaObject() : MetaObjectInterface;

    /**
     *
     * @return DataAggregationListInterface|DataAggregationInterface[]
     */
    public function getAggregations() : DataAggregationListInterface;

    /**
     * Returns TRUE if the data sheet has at least one aggregator and FALSE otherwise
     *
     * @return bool
     */
    public function hasAggregations() : bool;

    /**
     * Returns the root condition group with all filters of the data sheet
     *
     * @return ConditionGroupInterface
     */
    public function getFilters() : ConditionGroupInterface;

    /**
     * Replaces all filters of the data sheet by the given condition group
     *
     * @param ConditionGroup $condition_group            
     */
    public function setFilters(ConditionGroup $condition_group);

    /**
     * Removes all or specified rows of the data sheet without changing anything in the column structure
     *
     * @param int[]|NULL $rowIndexes
     * @param bool $reindex
     * @return DataSheetInterface
     */
    public function removeRows(array $rowIndexes = null, bool $reindex = true) : DataSheetInterface;

    /**
     * Removes a single row of the data sheet.
     * 
     * NOTE: remaining rows will get reindexed: e.g. if you remove row 2 from 4,
     * the remaining rows will have the indexs 0, 1, 2 and not 0, 2, 3!
     * 
     * This important when removing multiple rows by traversing a precalculated 
     * array with row indexes. If a row with a lower index is removed first,
     * all the rows with higher numbers will get reindexed an the precalculated
     * row number will not match anymore. To avoid this, start with higher
     * row indexes:
     * 
     * ```
     *  $rowsNumbers = getRowsToRemove($dataSheet);
     *  rsort($rowNumbers); // Remove higher row number first!!!
     *  foreach ($rowNumbers as $r) {
     *      $dataSheet->removeRow($r);
     *  }
     * ```
     * 
     * @param int $row_number
     * @param bool $reindex
     * @return DataSheetInterface
     */
    public function removeRow(int $row_number, bool $reindex = true) : DataSheetInterface;

    /**
     * Removes all rows with the given value in the UID column.
     * 
     * NOTE: this will reindex remaining rows in the data sheet!
     *
     * @param string $uid
     * @return DataSheetInterface
     */
    public function removeRowsByUid(string $uid) : DataSheetInterface;

    /**
     * Removes all rows from the specified column.
     * 
     * If it is the only column in the row, the entire row will be removed.
     *
     * @param string $column_name            
     * @return DataSheetInterface
     */
    public function removeRowsForColumn(string $column_name) : DataSheetInterface;
    
    /**
     * Removes duplicate rows only leaving the first occurrence.
     * 
     * Returns the removed rows with their original indexes
     * 
     * @return array
     */
    public function removeRowDuplicates() : array;

    /**
     * Returns TRUE if the sheet currently does not have data (= no rows) and FALSE otherwise.
     * 
     * @param bool $checkValues
     * 
     * @return bool
     */
    public function isEmpty(bool $checkValues = false) : bool;

    /**
     * Returns TRUE if the data in the sheet is up to date and FALSE otherwise (= if the data needs to be loaded)
     *
     * @return boolean
     */
    public function isFresh() : bool;
    
    /**
     * Returns a unique tag generated when the data is refreshed
     * 
     * The fresh stamp changes with every read operation or with every explicit setting data. Thus, comparing two stamps
     * from the same data sheet will give you an idea of whether the data was refreshed at the mean time.
     * 
     * @return string|NULL
     */
    public function getFreshStamp() : ?string;
    
    /**
     * Explicitly marks the sheet as fresh (TRUE) or not (FALSE).
     * 
     * @param bool $value
     * @return DataSheetInterface
     */
    public function setFresh(bool $value) : DataSheetInterface;

    /**
     * Returns TRUE if the sheet contains values entered by a user, that are not saved yet.
     *
     * The flag is set by the facade (via `user_input` in the sheet UXON) whenever the data
     * widget has unsaved changes. Logic working with such a sheet may add missing columns,
     * but must never replace its existing values with data from the data source - regardless
     * of `isFresh()`. Write operations do not reset the flag - the facades do not report it
     * in the response of actions, that modified data.
     *
     * **IMPORTANT:** the flag comes from the browser and can be manipulated. Never use it
     * for permission checks!
     *
     * @return bool
     */
    public function hasUserInput() : bool;

    /**
     * Marks the sheet as containing unsaved user input (TRUE) or not (FALSE).
     *
     * @param bool $value
     * @return DataSheetInterface
     */
    public function setUserInput(bool $value) : DataSheetInterface;

    /**
     * Returns true if the data sheet will load all available data when performing data_read().
     * In general this is the case,
     * if neither filters nor UIDs in the data rows are specified. This method is mainly usefull for error detection, as
     * it is generally not a good idea to delete or update the entire data - it is always a good idea to have some filters.
     *
     * @return boolean
     */
    public function isUnfiltered() : bool;

    /**
     * Returns TRUE if the data sheet has neither content nor filters - and thus will not contain any meaningfull data if read.
     *
     * @return boolean
     */
    public function isBlank() : bool;

    /**
     * Returns TRUE if the data sheet has no sorters and FALSE otherwise.
     *
     * @return boolean
     */
    public function isUnsorted() : bool;
    
    /**
     * Returns TRUE if the sheet includes only part of the data in the data source and FALSE otherwise.
     * 
     * @return bool
     */
    public function isPaged() : bool;

    /**
     * Override the automatic `isPaged()` detection - whether the read left additional rows in its data sources.
     *
     * @param bool $value
     * @return DataSheetInterface
     */
    public function setPaged(bool $value) : DataSheetInterface;

    /**
     * Returns TRUE if the data of this sheet can/should be cached.
     * 
     * By default, a data sheet is considered cacheable, if:
     * 
     * - It is explicitly marked as cacheable via `setCacheable(true)`
     * - OR is not explicitly marked as uncacheable via `setCacheable(false)`
     *  - AND it has no columns with binary data
     * 
     * @return bool
     */
    public function isCacheable() : bool;

    /**
     * Mark the sheet as cacheable or not explicitly
     *
     * Marking a DataSheet as not-cacheable will make sure it is NEVER cached, so any `dataRead()` will always query
     * the data source.
     *
     * @param bool $trueOrFalse
     * @return DataSheetInterface
     */
    public function setCacheable(bool $trueOrFalse) : DataSheetInterface;

    public function getRowsLimit() : ?int;

    public function setRowsLimit(?int $value) : DataSheetInterface;

    public function getRowsOffset() : int;

    public function setRowsOffset(int $value) : DataSheetInterface;

    /**
     * Makes the data sheet unpaged, so that all rows matching the filters will be loaded when reading the data.
     * 
     * @return DataSheetInterface
     */
    public function removePagination() : DataSheetInterface;

    /**
     * Merges the current data sheet with another one.
     *
     * If `$overwriteValues = TRUE`, values of the other sheet overwrite identical columns in the
     * current sheet. Otherwise, current values take precedence, even when empty.
     * 
     * ## Comparison with other data sheet combination methods
     *
     * Choosing an approach to combining data sheets (all modify in-memory data, not the data source!):
     * - `setRowValues()` patches supplied cells at a known numeric row number without key matching.
     *   Omitted cells stay unchanged. With `$overwrite = FALSE`, it fills cells that are empty
     *   according to their data type, unlike `merge()`, which preserves existing empty values.
     * - `addRow()`/`addRows()` append or insert rows. With `$merge_uid_dublicates = TRUE`, they merge
     *   supplied cells into the first matching UID row, or append if none matches. Supplied
     *   values overwrite existing ones; there is no fill-empty-cells option.
     * - `joinLeft()` matches arbitrary key columns, supports relation-path prefixes and duplicates
     *   left rows for multiple right matches. Matching right values overwrite left values,
     *   even when empty.
     * - `merge()` requires the same metaobject and normally delegates to a UID-based `joinLeft()`.
     *   With `$overwriteValues = FALSE`, it joins onto a copy of the other sheet, so the resulting
     *   row set/order can differ from this sheet's original rows.
     * - `importRows()` copies matching columns by row position, not UID, and requires compatible
     *   row counts and metaobjects. It normally recalculates formulas and can bring across UID
     *   and system columns. `setColumnValues()` replaces one whole column without row matching.
     * 
     * ## Performance considerations
     *
     * Performance guidance (these operations are not interchangeable):
     * - For a few cells in a known row, prefer `setRowValues()`: it avoids row searches and creating
     *   another sheet. `setCellValue()` also avoids expression lookup when the column name is
     *   known and no fill-empty-cells logic is needed.
     * - For whole, already aligned columns, prefer `setColumnValues()`, or `importRows()` for a
     *   compatible sheet: bulk writes avoid repeated per-cell expression lookups. Formula
     *   recalculation in `importRows()` can add work.
     * - UID-deduplicating `addRows()` and keyed `joinLeft()`/`merge()` repeatedly search rows in the
     *   current implementation. Use them when key matching is needed, not for known positions.
     *   `merge()` adds wrapper work and copies a sheet in its non-overwriting branch; duplicate
     *   join matches add row-copying and insertion work.
     *
     * @see setRowValues()
     * @see setCellValue()
     * @see setColumnValues()
     * @see addRow()
     * @see addRows()
     * @see joinLeft()
     * @see importRows()
     *
     * @param DataSheetInterface $other_sheet
     * @param bool $overwriteValues
     * @param bool $addColumns
     * @return DataSheetInterface
     */
    public function merge(DataSheetInterface $other_sheet, bool $overwriteValues = true, bool $addColumns = true) : DataSheetInterface;

    public function getMetaObjectRelationPath(MetaObjectInterface $related_object);

    /**
     * Clones the data sheet and returns the new copy.
     * The copy will point to the same meta object, but will
     * have separate columns, filters, aggregations, etc.
     *
     * {@inheritDoc}
     * @see iCanBeCopied::copy()
     */
    public function copy() : self;

    /**
     *
     * @return string|null
     */
    public function getUidColumnName() : ?string;

    /**
     *
     * @param DataColumnInterface $column            
     * @return DataSheetInterface
     */
    public function setUidColumn(DataColumnInterface $column) : DataSheetInterface;

    /**
     * Returns TRUE if all data in this sheet passes all validation schecks and FALSE otherwise.
     * Apart from automatic validation based on the meta model (e.g. data types, etc.), custom validators can be
     * easily added by creating object behaviours listening to validation events. If they detect invalid data,
     * they would only need to call data_mark_invalid() and the sheet will fail validation in any case.
     *
     * @triggers \exface\Core\Events\DataSheet\OnBeforeValidateDataEvent
     * @triggers \exface\Core\Events\DataSheet\OnValidateDataEvent
     * 
     * @return bool
     */
    public function dataValidate() : bool;

    /**
     * Marks the data in this sheet as invalid causing the validation to fail in any case
     * 
     * @return DataSheetInterface
     */
    public function dataMarkInvalid() : DataSheetInterface;
    
    /**
     * Returns TRUE if at least one column has a footer and FALSE otherwise.
     * 
     * @return bool
     */
    public function hasColumTotals() : bool;
    
    /**
     * Returns a new data sheet with the same columns, but only containing rows, that match the given filter.
     * 
     * Rows are re-indexed, they will not keep their original indexes!
     * 
     * @param ConditionalExpressionInterface $filter
     * @param bool $readMissingData
     * @return DataSheetInterface
     */
    public function extract(ConditionalExpressionInterface $filter, bool $readMissingData = false, ?DataLogBookInterface $logbook = null) : DataSheetInterface;

    /**
     * Returns the indexes of rows matching the given conditions (starting with 0)
     *
     * @param ConditionalExpressionInterface $conditionOrGroup
     * @param bool $readMissingData
     * @return int[]
     */
    public function findRows(ConditionalExpressionInterface $conditionOrGroup, bool $readMissingData = false, ?DataLogBookInterface $logbook = null) : array;

    /**
     * Returns a copy of this data sheet, that only contains system columns.
     * 
     * The optional arguments allow to further control what column stay:
     * 
     * - `$keepAggregated` will keep MODIFIED_ON:MAX by default, but will remove it if set to FALSE.
     * - `$keepRelated` will remove system columns of related attributes by default - unless set to TRUE.
     *
     * @param bool $keepAggregated
     * @param bool $keepRelated
     * @return DataSheetInterface
     */
    public function extractSystemColumns(bool $keepAggregated = true, bool $keepRelated = false) : DataSheetInterface;
    
    /**
     * Sorts the current rows using the sorters defined in the sheet or a given sorter list.
     * 
     * By default, all values of the sorted columns are normalized before sorting. This is
     * important for certain data types like dates or numbers. This behavior can be explicitly
     * disabled by passing `$normalizeValues = false` to the method.
     * 
     * @param DataSorterListInterface|null $sorters
     * @param bool $normalizeValues
     * @return DataSheetInterface
     */
    public function sort(DataSorterListInterface $sorters = null, bool $normalizeValues = true) : DataSheetInterface;

    /**
     * Sorts rows of this datasheet to match the order those in another datasheet by matching UIDs per row.
     *
     * NOTE: Both sheets must have a UID column!
     *
     * @param DataSheetInterface $otherSheet
     * @throws DataSheetRuntimeError
     * @return DataSheetInterface
     */
    public function sortLike(DataSheetInterface $otherSheet) : DataSheetInterface;
    
    /**
     * Returns TRUE if the data will be aggregated to a single line when loading.
     * 
     * This is the case, if all columns have an aggregator - even if there are
     * no aggregators explicitly defined for the sheet.
     * 
     * @return bool
     */
    public function hasAggregateAll() : bool;
    
    /**
     * Returns rows from the data sheet. Encrypted values are returned decrypted.
     * 
     * @param int $how_many
     * @param int $offset
     * @param string|null $secret
     * @return array[]
     */
    public function getRowsDecrypted(int $how_many = 0, int $offset = 0, string $secret = null) : array;
    
    /**
     * Returns TRUE if automatic sorting according to the metamodel is to be used and FALSE otherwise.
     * 
     * @return bool
     */
    public function getAutoSort() : bool;
    
    /**
     * Disable/enable automatic sorting according to the metamodel
     * 
     * @param bool $value
     * @return DataSheetInterface
     */
    public function setAutoSort(bool $value) : DataSheetInterface;
    
    /**
     * Substitues values in columns with DataType marked as sensitive with 'CENSORED'
     *
     * @return DataSheetInterface
     */
    public function getCensoredDataSheet() : DataSheetInterface;

    /**
     * Returns the only row from the data sheet or throws an error if it has no rows or more than one.
     * 
     * Returns the row as an array: `[col1 => val1, col2 => val2, ...]`.
     * 
     * This method is a convenient replacement for row number checks.
     *
     * @param string|null $errorOnNotFound
     * @param string|null $errorOnMultiple
     * 
     * @return array
     * 
     * @throws DataNotFoundError if none or more then one row is within the datasheet
     */
    public function getSingleRow(string $errorOnNotFound = null, string $errorOnMultiple = null) : array;

    /**
     * Returns a copy of this sheet containing only the rows with the provided indexes
     * 
     * 
     * 
     * @param int[] $rowIndexes
     * @return DataSheetInterface
     */
    public function extractRows(array $rowIndexes, bool $reindex = true) : DataSheetInterface;

    /**
     * Copies this instance and aggregates it based on the key column of a specified other sheet.
     *
     * Values found in `$otherKeyColumn` will be de-aggregated and then matched with values found in `$selfKeyColumn`
     * to collect the data that needs to be aggregated.
     *
     * Then all `$aggregationsPerColumn` are performed on the collected data. The resulting sheet will contain
     * matching keys for each value in `$otherKeyColumn` and only columns for which you provided aggregations. Since
     * it is fully aggregated and has a matching key column, you can JOIN the result sheet with the `$otherSheet`.
     *
     * @param DataSheetInterface  $otherSheet
     * @param DataColumnInterface $otherKeyColumn
     * @param DataColumnInterface $selfKeyColumn
     * @param array               $aggregationsPerColumn
     * Specify the aggregations you want to be performed per column. You can specify any number of aggregations per 
     * column. The array must have the following structure:
     * ```
     *  [
     *      'colName1' => [ AggregatorInterface, ... , AggregatorInterface ],
     *      'colName2' => [ AggregatorInterface, ... , AggregatorInterface ],
     *      ...
     *  ]
     * ```
     * @return DataSheetInterface
     */
    public function aggregateLike(
        DataSheetInterface $otherSheet,
        DataColumnInterface $otherKeyColumn,
        DataColumnInterface $selfKeyColumn,
        array $aggregationsPerColumn
    ) : DataSheetInterface;
}