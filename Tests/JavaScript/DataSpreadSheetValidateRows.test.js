/* Run: node Tests/JavaScript/DataSpreadSheetValidateRows.test.js (from Core).
 * Also callable from a browser as testDataSpreadSheetValidateRows(traitSource).
 *
 * Checks, that validateAll() and hasInvalidCells() of the spreadsheet only look at the given rows
 * if a button passes only some rows to its action (e.g. selected rows). No application data is used.
 */
function testDataSpreadSheetValidateRows(source) {
    var checks = 0;
    function check(label, actual, expected) {
        checks++;
        if (JSON.stringify(actual) !== JSON.stringify(expected)) {
            throw new Error(label + ': expected ' + JSON.stringify(expected) + ', got ' + JSON.stringify(actual));
        }
    }
    var start = source.indexOf('        validateAll: function(');
    var end = source.indexOf('        refreshConditionalColumnVisibility: function(', start);
    if (start < 0 || end < 0) throw new Error('Validation methods not found');
    var methods = source.slice(start, end).replace(/\{\$this->getMinSpareRows\(\)\}/g, '1');

    // Cells of the fake table: one cell per row, rows 1 and 2 are invalid. The last row is a spare row.
    var aInvalid = [false, true, true, false];
    var aSelected = [];
    var aValidatedRows = [];
    var oJExcel = {
        getData: function() { return aInvalid.map(function(b, i) { return ['v' + i]; }); },
        getCell: function(sName) { return {row: parseInt(sName.substring(1), 10) - 1}; },
        getSelectedRows: function() { return aSelected; }
    };
    var jspreadsheet = {getColumnName: function(i) { return String.fromCharCode(65 + i); }};
    var $ = function(mTarget) {
        if (mTarget && mTarget.tbodyCells) {
            return {
                find: function(sSelector) {
                    var aCells = mTarget.tbodyCells.filter(function() { return sSelector.indexOf('invalid') !== -1; });
                    return {
                        length: aCells.length,
                        each: function(fn) {
                            for (var i = 0; i < aCells.length; i++) {
                                if (fn.call(aCells[i]) === false) break;
                            }
                        }
                    };
                }
            };
        }
        return {removeClass: function() {}, addClass: function() {}};
    };
    var oDom = {tbodyCells: []};
    function refreshDom() {
        oDom.tbodyCells = [];
        aInvalid.forEach(function(bInvalid, i) {
            if (bInvalid) {
                oDom.tbodyCells.push({getAttribute: function(sAttr) { return sAttr === 'data-y' ? String(i) : null; }});
            }
        });
    }
    var widget = new Function('$', 'jspreadsheet', 'return ({' + methods + '});')($, jspreadsheet);
    widget._dom = oDom;
    widget.getDoNotValidate = function() { return false; };
    widget.getJExcel = function() { return oJExcel; };
    widget.validateCell = function(oCell, iCol, iRow, mValue) {
        aValidatedRows.push(iRow);
        return mValue;
    };
    refreshDom();

    widget.validateAll();
    check('all rows validated without filter (spare row skipped)', aValidatedRows, [0, 1, 2]);

    aValidatedRows = [];
    widget.validateAll([1]);
    check('only the given row validated', aValidatedRows, [1]);

    aValidatedRows = [];
    widget.validateAll([]);
    check('no rows validated for an empty list', aValidatedRows, []);

    check('invalid cells found without filter', widget.hasInvalidCells(), true);
    check('invalid selected row found', widget.hasInvalidCells([2]), true);
    check('invalid row outside of the given rows is ignored', widget.hasInvalidCells([0, 3]), false);
    check('empty row list has no invalid cells', widget.hasInvalidCells([]), false);

    aSelected = [0];
    check('selected row indexes', widget.getSelectedRowIndexes(), [0]);
    oJExcel.getSelectedRows = function() { return null; };
    check('no selection gives an empty list', widget.getSelectedRowIndexes(), []);

    return checks;
}

if (typeof module !== 'undefined' && module.exports) {
    var fs = require('fs');
    var path = require('path');
    var source = fs.readFileSync(path.join(__dirname, '../../Facades/AbstractAjaxFacade/Elements/JExcelTrait.php'), 'utf8');
    console.log('Passed ' + testDataSpreadSheetValidateRows(source) + ' row validation checks.');
}
