<?php
namespace exface\Core\Tests\PHPUnit\Unit\Facades;

use exface\Core\CommonLogic\Model\Model;
use exface\Core\CommonLogic\Workbench;
use exface\Core\DataConnectors\TransparentConnector;
use exface\Core\Facades\AbstractAjaxFacade\AbstractAjaxFacade;
use exface\Core\Factories\DataConnectionFactory;
use exface\Core\Factories\DataSheetFactory;
use exface\Core\Factories\MetaObjectFactory;
use exface\Core\Factories\ResultFactory;
use exface\Core\Factories\TaskFactory;
use exface\Core\QueryBuilders\DummyQueryBuilder;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use ReflectionMethod;

/**
 * Covers, when ajax facades report unsaved user input of a data result to the browser.
 * 
 * Uses a real workbench with a temporary object: no database or persisted model required.
 * 
 * @author Miriam Seitz
 */
class AjaxFacadeUserInputResponseTest extends TestCase
{
    /**
     * {@inheritDoc}
     * @see TestCase::tearDown()
     */
    protected function tearDown() : void
    {
        MetaObjectFactory::clearCache(null, true, true);
    }

    /**
     * Merged user input must be reported, so the widget keeps treating its values as unsaved.
     */
    public function testReadResultWithUserInputIsReported() : void
    {
        $this->assertTrue($this->buildResponseJson(true, false)['user_input'] ?? false);
    }

    /**
     * Data of a write is stored now, so it is not user input anymore - even if the sheet still carries the flag.
     */
    public function testModifyingResultDoesNotReportUserInput() : void
    {
        $this->assertArrayNotHasKey('user_input', $this->buildResponseJson(true, true));
    }

    /**
     * Regular data results do not get the extra property.
     */
    public function testResultWithoutUserInputIsNotReported() : void
    {
        $this->assertArrayNotHasKey('user_input', $this->buildResponseJson(false, false));
    }

    /**
     * Builds the response for a data result and returns its decoded JSON body.
     * 
     * @param bool $userInput
     * @param bool $dataModified
     * @return array
     */
    private function buildResponseJson(bool $userInput, bool $dataModified) : array
    {
        $workbench = new Workbench(['SERVER.INSTALLATION_NAME' => 'ajax-user-input-test']);
        (new \ReflectionProperty(Workbench::class, 'mm'))->setValue($workbench, new Model($workbench));
        $connection = DataConnectionFactory::createFromPrototype($workbench, TransparentConnector::class);
        $object = MetaObjectFactory::createTemporary($workbench, 'ajax_user_input_rows', '', DummyQueryBuilder::class, $connection);
        MetaObjectFactory::addAttributeTemporary($object, 'NAME', 'NAME', 'NAME');
        
        $sheet = DataSheetFactory::createFromObject($object);
        $sheet->getColumns()->addFromExpression('NAME');
        $sheet->addRows([['NAME' => 'x']])->setUserInput($userInput);
        $result = ResultFactory::createDataResult(TaskFactory::createFromDataSheet($sheet), $sheet, 'Done');
        $result->setDataModified($dataModified);
        
        $facade = $this->getMockBuilder(AbstractAjaxFacade::class)->disableOriginalConstructor()
            ->onlyMethods(['buildResponseData', 'getPageTemplateFilePathDefault', 'buildHeadersCommon', 'buildHeadersForAjax', 'isRequestAjax'])
            ->getMock();
        $facade->method('buildResponseData')->willReturn(['rows' => []]);
        $facade->method('buildHeadersCommon')->willReturn([]);
        $facade->method('buildHeadersForAjax')->willReturn([]);
        $facade->method('isRequestAjax')->willReturn(true);
        
        $method = new ReflectionMethod(AbstractAjaxFacade::class, 'createResponseFromTaskResult');
        $response = $method->invoke($facade, $this->createMock(ServerRequestInterface::class), $result);
        return json_decode((string) $response->getBody(), true);
    }
}
