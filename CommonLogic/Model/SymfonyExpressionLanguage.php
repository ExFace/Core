<?php

namespace exface\Core\CommonLogic\Model;

use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\ExpressionLanguage\ExpressionLanguage;
use Symfony\Component\ExpressionLanguage\ParsedExpression;
use Psr\Cache\CacheItemPoolInterface;
use exface\Core\CommonLogic\WorkbenchCache;
use exface\Core\Interfaces\Formulas\FormulaExpressionLanguageInterface;
use exface\Core\Interfaces\WorkbenchInterface;
use exface\Core\Interfaces\WorkbenchDependantInterface;
use exface\Core\Interfaces\Formulas\FormulaInterface;
use exface\Core\Interfaces\Selectors\AliasSelectorInterface;
use exface\Core\Factories\FormulaFactory;
use exface\Core\CommonLogic\DataSheets\DataColumn;
use exface\Core\Interfaces\DataSheets\DataSheetInterface;

/**
 * Wraper class to evaluate a formula expression using Symfony/ExpressionLanguage
 * 
 * @author ralf.mulansky
 *
 */
class SymfonyExpressionLanguage implements FormulaExpressionLanguageInterface, WorkbenchDependantInterface
{
    private const CACHE_POOL = '_parsed_expressions_v2';
    private const CACHE_MAX_ITEMS_IN_MEMORY = 512;

    private $workbench = null;
    
    private $dataSheet = null;
    
    private $dataSheetRowIdx = null;
    
    /**
     * 
     * @param WorkbenchInterface $workbench
     * @param DataSheetInterface $dataSheet
     * @param int $rowIdx
     */
    public function __construct(WorkbenchInterface $workbench, DataSheetInterface $dataSheet = null, int $rowIdx = null)
    {
        $this->workbench = $workbench;    
        $this->dataSheet = $dataSheet;
        $this->dataSheetRowIdx = $rowIdx;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\Formulas\FormulaExpressionLanguageInterface::evaluate()
     */
    public function evaluate(FormulaInterface $formula, array $row)
    {
        $exface = $this->getWorkbench();
        
        $formula->setDataContext($this->dataSheet, $this->dataSheetRowIdx);
        
        $expressionLanguage = new ExpressionLanguage();
        $expression = $formula->__toString();
        $name = $formula->getFormulaName();
        
        // Add callbacks for nested formulas (just those, that really are used!)
        // ExpressionLanguage does not support formulas with a namespace delimiter(e.g. 'exface.Core.AddDays()')
        // Therefore we have to replace the namespace delimiter with the supported character '_'
        $fixedName = str_replace(AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, '_', $name);
        $expression = str_replace($name, $fixedName, $expression);
        $this->addFormulaToExpressionLanguage($expressionLanguage, $fixedName, $formula);
        $tokenStream = $formula->getTokenStream();
        $nestedFormulas = $tokenStream?->getNestedFormulas() ?? [];
        
        foreach ($nestedFormulas as $index => $funcName) {
            $fixedName = str_replace(AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, '_', $funcName);
            $expression = str_replace($funcName, $fixedName, $expression);
            // Use dummy classes as nested formulas (without a token stream as all tokens were already
            // evaluated in this formula - this saves us lots of parsing!
            $nestedStream = new NestedTokenStream($index, $funcName, $tokenStream);
            $nestedFormula = FormulaFactory::createFromTokenStream($exface, $nestedStream);
            $this->addFormulaToExpressionLanguage($expressionLanguage, $fixedName, $nestedFormula);
        }
        
        // Add the columns of the current data sheet row as variable arguments. In some cases, having just
        // the column names is not enough in the array of formula arguments. Some preprocessing is needed
        // to ensure, all formulas will find their values.
        // 1. ensure all attributes have the correct relations pqths
        // Note, that if the formula has a relation path, the tokens will not contain it! So
        // we need to replace attribute aliases _without_ the formulas relation path with
        // column names _with_ relation path!
        // For example, if we have `Concatenate(lat, ',', lng)` (a formula to get the latlng coordinates
        // from both values separately) used with the relation path `location`, than `lat` needs
        // to be replaced with `location__lat` and `lng` with `location__lng` to match the column
        // names in the provided data row.
        // 2. If the column name is different from the attribute alias, make sure the array of arguments
        // has both!
        // TODO parse the values before evaluating the column?
        $attrsArgs = $formula->getRequiredAttributes(false);
        $attrsRequired = $formula->getRequiredAttributes(true);
        // Cache the colName => exprString here to quickly access in the foreach
        if ($this->dataSheet !== null) {
            $attrsExprs = $this->dataSheet->getColumns()->getColumnsExpressions();
        } else {
            $attrsExprs = null;
        }
        foreach ($attrsRequired as $i => $attrAlias) {
            $columnName = DataColumn::sanitizeColumnName($attrAlias);
            $expression = str_replace($attrsArgs[$i], $columnName, $expression);
            // If the column name is different from the attribute alias, make sure the array of arguments
            // has both!
            if (! array_key_exists($columnName, $row) && $attrsExprs !== null && false !== $colNameFromExpr = array_search($attrAlias, $attrsExprs, true)) {
                $row[$columnName] = $row[$colNameFromExpr] ?? null;
            }
        }
        $parsed = $this->parseExpression($expressionLanguage, $expression, array_keys($row));
        $value = $expressionLanguage->evaluate($parsed, $row);
        
        $formula->setDataContext(null);
        
        return $value;
    }

    /**
     * Reuses parsed expressions across requests without caching formula results.
     * The available variables are part of the key because the parser validates them.
     */
    private function parseExpression(ExpressionLanguage $language, string $expression, array $names) : ParsedExpression
    {
        sort($names, SORT_STRING);
        $cache = $this->getParsedExpressionCache();
        $item = $cache->getItem(hash('sha256', serialize([$expression, $names])));
        $parsed = $item->get();
        if ($parsed instanceof ParsedExpression) {
            return $parsed;
        }

        $parsed = $language->parse($expression, $names);
        $cache->save($item->set($parsed));
        return $parsed;
    }

    /**
     * Uses APCu when configured or serialized files instead of executable PHP cache files.
     */
    private function getParsedExpressionCache() : CacheItemPoolInterface
    {
        $workbench = $this->getWorkbench();
        $cache = $workbench->getCache();
        if (! $cache->hasPool(self::CACHE_POOL)) {
            $pool = $cache->isDisabled()
                ? new ArrayAdapter(0, false, 0, self::CACHE_MAX_ITEMS_IN_MEMORY)
                : WorkbenchCache::createSerializedPool($workbench, self::CACHE_POOL);
            $cache->addPool(self::CACHE_POOL, $pool);
        }
        return $cache->getPool(self::CACHE_POOL, false);
    }
    
    /**
     * Add a given `formula` with the given `funcName` to the given `ExpressionLanguage` instance
     *
     * @param ExpressionLanguage $expressionLanguage
     * @param string $funcName
     * @param FormulaInterface $formula
     * @return FormulaInterface
     */
    protected function addFormulaToExpressionLanguage(ExpressionLanguage $expressionLanguage, string $funcName, FormulaInterface $formula) : FormulaInterface
    {
        $expressionLanguage->register($funcName, function ($str) {}, function() use ($formula) {
            //get all arguments given to the function
            $args = func_get_args();
            //cut of the first one as it is the array given to the evaluate function call as second argument
            array_shift($args);
            $formula->setDataContext($this->dataSheet, $this->dataSheetRowIdx);
            $result = call_user_func_array([
                $formula,
                'run'
            ], $args);
            $formula->setDataContext(null);
            return $result;
        });
        return $formula;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->workbench;
    }
}