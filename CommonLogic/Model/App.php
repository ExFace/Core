<?php
namespace exface\Core\CommonLogic\Model;

use exface\Core\CommonLogic\Selectors\FormulaSelector;
use exface\Core\Exceptions\FileNotFoundError;
use exface\Core\Interfaces\AppInterface;
use exface\Core\Factories\ConfigurationFactory;
use exface\Core\Interfaces\ConfigurationInterface;
use exface\Core\Interfaces\Selectors\PermalinkSelectorInterface;
use exface\Core\Interfaces\Tasks\TaskInterface;
use exface\Core\Interfaces\Tasks\ResultInterface;
use exface\Core\Interfaces\Contexts\ContextManagerInterface;
use exface\Core\Interfaces\TranslationInterface;
use exface\Core\Interfaces\InstallerInterface;
use exface\Core\CommonLogic\Translation\AppTranslation;
use exface\Core\CommonLogic\AppInstallers\AppInstallerContainer;
use exface\Core\Interfaces\WidgetInterface;
use exface\Core\Exceptions\LogicException;
use exface\Core\Interfaces\Selectors\AppSelectorInterface;
use exface\Core\Interfaces\Selectors\AliasSelectorInterface;
use exface\Core\Interfaces\Selectors\SelectorInterface;
use exface\Core\Interfaces\Selectors\PrototypeSelectorInterface;
use exface\Core\Interfaces\Selectors\ActionSelectorInterface;
use exface\Core\Interfaces\Actions\ActionInterface;
use exface\Core\Exceptions\UnexpectedValueException;
use exface\Core\Factories\SelectorFactory;
use exface\Core\Exceptions\AppComponentNotFoundError;
use exface\Core\Interfaces\Exceptions\NotFoundExceptionInterface;
use exface\Core\Interfaces\Log\LoggerInterface;
use exface\Core\Interfaces\Selectors\FacadeSelectorInterface;
use exface\Core\Interfaces\Selectors\QueryBuilderSelectorInterface;
use exface\Core\Interfaces\Selectors\BehaviorSelectorInterface;
use exface\Core\Interfaces\Selectors\ContextSelectorInterface;
use exface\Core\Interfaces\Selectors\DataConnectorSelectorInterface;
use exface\Core\Interfaces\Selectors\DataTypeSelectorInterface;
use exface\Core\Interfaces\Selectors\FormulaSelectorInterface;
use exface\Core\Interfaces\Selectors\ModelLoaderSelectorInterface;
use exface\Core\Interfaces\Selectors\FileSelectorInterface;
use exface\Core\DataTypes\StringDataType;
use exface\Core\Interfaces\Selectors\ClassSelectorInterface;
use exface\Core\CommonLogic\Traits\AliasTrait;
use exface\Core\Contexts\DataContext;
use exface\Core\Interfaces\Selectors\WidgetSelectorInterface;
use exface\Core\DataTypes\PhpFilePathDataType;
use exface\Core\DataTypes\FilePathDataType;
use exface\Core\Exceptions\Actions\ActionNotFoundError;
use exface\Core\Exceptions\AppNotFoundError;
use exface\Core\CommonLogic\Traits\ImportUxonObjectTrait;
use exface\Core\CommonLogic\UxonObject;
use exface\Core\Exceptions\RuntimeException;
use exface\Core\CommonLogic\AppInstallers\MetaModelInstaller;
use exface\Core\CommonLogic\AppInstallers\ComponentRegistryInstaller;
use exface\Core\CommonLogic\AppInstallers\AppDocsInstaller;

/**
 * This is the base implementation of the AppInterface aimed at providing an
 * generic app instance.
 * 
 * Apps defined in the meta model will be represented by this generc app. If an 
 * app requires extra features (i.e. custom installers, another folder structure, etc.), 
 * it should get it's own app class (appfolder\MyAppAliasApp.php).
 * 
 * If extending the generic app, it is recommmended to keep it's folder structure, which
 * is well visible in the Core app. Changing folder names and path convetions, the
 * get(), has() and/or getSelectorForComponent() methods must be overridden.
 * 
 * The generic app provides default configuration and translation implementation, which
 * again, may be changed if neccessary.
 * 
 * @author Andrej Kabachnik
 *
 */
class App implements AppInterface
{
    use AliasTrait;
    
    use ImportUxonObjectTrait;
    
    const CONFIG_FOLDER_IN_APP = 'Config';
    
    const CONFIG_FOLDER_IN_USER_DATA = '.config';
    
    const CONFIG_FILE_SUFFIX = 'config';
    
    const CONFIG_FILE_EXTENSION = '.json';
    
    private $selector = null;

    private $aliasWithNamesape = null;
    
    private $uid = null;
    
    private $vendor = null;
    
    private $directory = '';
    
    private $config = null;
    
    private $context_data_default_scope = null;
    
    private $translator = null;
    
    private $selector_cache = [];
    
    private $defaultLanguageCode = null;
    
    private $name;
    
    /**
     *
     * @param AppSelectorInterface $selector
     * @deprecated use AppFactory instead!
     */
    public function __construct(AppSelectorInterface $selector)
    {
        $this->selector = $selector;
        $this->init();
    }
    
    /**
     * This ist the startup-method for apps.
     * Anything put here will be run right after the app is instantiated. By default it does not do anything!
     * This method is handy to initialize some dependencies, variables, etc.
     *
     * @return void
     */
    protected function init()
    {}
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AliasInterface::getAliasWithNamespace()
     */
    public function getAliasWithNamespace()
    {
        // We want the app to return the exact alias event if the selector it was created from has wrong case.
        // So check if the alias has the correct case and cache the result.
        if ($this->aliasWithNamesape === null) {
            // Get the alias from the selector. That will often be computed from the file path, so
            // it might be completely lowercased depending on how the composer package was installed.
            // We can't rely on the namespace here as the app class might be the core App if 
            // the app we are loading has no own app class.
            $aliasFromSelector = $this->getSelector()->getAppAlias();
            if ($aliasFromSelector === mb_strtolower($aliasFromSelector)) {
                $this->getWorkbench()->model()->getModelLoader()->loadApp($this);
            } else {
                $this->aliasWithNamesape = $aliasFromSelector;
            }
        }
        return $this->aliasWithNamesape;
    }
    
    /**
     * 
     * @param string $alias
     * @return AppInterface
     */
    protected function setAlias(string $aliasWithNamesape) : AppInterface
    {
        // If there are case-differences in the alias, update it! We want the app to return the exact
        // alias event if the selector it was created from has wrong case
        if ($this->$aliasWithNamesape === null) {
            if (strcasecmp($aliasWithNamesape, $this->getSelector()->getAppAlias()) !== 0) {
                throw new RuntimeException('Cannot change the alias of an app at runtime! Please change it in the model before loading the app.');
            }
            $this->aliasWithNamesape = $aliasWithNamesape;
            list ($namespace, $alias) = explode(AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, $aliasWithNamesape);
            $this->alias = $alias;
        } else
        // Otherwise just doublecheck, that the alias will not change!
        if (strcasecmp($aliasWithNamesape, $this->aliasWithNamesape) !== 0) {
            throw new RuntimeException('Cannot change the alias of an app at runtime! Please change it in the model before loading the app.');
        }
        
        return $this;
    }
    
    /**
     * 
     * @return string
     */
    protected function getClassnameSuffixToStripFromAlias() : string
    {
        return 'App';
    }
    
    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\AppInterface::getDirectory()
     */
    public function getDirectory()
    {
        if (! $this->directory) {
            $vendorDir = $this->getWorkbench()->filemanager()->getPathToVendorFolder();
            // Replace dots in the alias by the DIRECTORY_SEPARATOR
            $dirCaseSensitive = str_replace(AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, DIRECTORY_SEPARATOR, $this->getSelector()->getAppAlias());
            // By default, we use composer packages. Since the must be lowercase as of composer 2.0,
            // we just lowercase the app's alias here.
            $dir = strtolower($dirCaseSensitive);
            // However, earlier apps have non-lowercased folder names, so if the folder does
            // not exist, we check, if the case sensitive path is there. If so, use it. Otherwise
            // the app was never exported, so we can still assume the lowercased path.
            if (file_exists($vendorDir . DIRECTORY_SEPARATOR . $dir) === false) {
                if (file_exists($vendorDir . DIRECTORY_SEPARATOR . $dirCaseSensitive)) {
                    $this->directory = $dirCaseSensitive;
                    return $dirCaseSensitive;
                }
            }
            $this->directory = $dir;
        }
        return $this->directory;
    }
    
    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\AppInterface::getDirectoryAbsolutePath()
     */
    public function getDirectoryAbsolutePath()
    {
        return $this->getWorkbench()->filemanager()->getPathToVendorFolder() . DIRECTORY_SEPARATOR . $this->getDirectory();
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AliasInterface::getNamespace()
     */
    public function getNamespace()
    {
        return $this->selector->getVendorAlias();
    }
    
    /**
     * Return the applications vendor (first part of the namespace)
     *
     * @return string
     */
    public function getVendor()
    {
        return $this->getSelector()->getVendorAlias();
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\WorkbenchDependantInterface::getWorkbench()
     */
    public function getWorkbench()
    {
        return $this->getSelector()->getWorkbench();
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::getConfig()
     */
    public function getConfig()
    {
        if (is_null($this->config)) {
            $this->setConfig($this->loadConfigFiles());
        }
        return $this->config;
    }
    
    /**
     * Replaces the current configuration for this app by the given one.
     *
     * @param ConfigurationInterface $configuration
     * @return AppInterface
     */
    protected function setConfig(ConfigurationInterface $configuration)
    {
        $this->config = $configuration;
        return $this;
    }
    
    /**
     * Loads configuration files from the app folder and the installation config folder and merges the respecitve config options
     * into the given configuration object.
     *
     * This method is handy if an app needs to create some custom base config object and load the config files on that. In this case,
     * simply overwrite the getConfig() method to pass a non-empty $base_config.
     *
     * @param ConfigurationInterface $base_config
     * @return \exface\Core\Interfaces\ConfigurationInterface
     */
    protected function loadConfigFiles(ConfigurationInterface $base_config = null)
    {
        $config = ! is_null($base_config) ? $base_config : ConfigurationFactory::createFromApp($this);
        
        // Load the default config of the app. Do not pass a scope to the loader,
        // beacuase the packaged config file should not be edited programmatically.
        $config->loadConfigFile($this->getConfigFolder() . DIRECTORY_SEPARATOR . $this->getConfigFileName());
        
        // Load the installation config of the app
        $config->loadConfigFile($this->getWorkbench()->filemanager()->getPathToConfigFolder() . DIRECTORY_SEPARATOR . $this->getConfigFileName(), AppInterface::CONFIG_SCOPE_INSTALLATION);
        
        // Load the user config if the workbench is already fully started and thus the user is known
        if ($this->getWorkbench()->isStarted()) {
            $config->loadConfigFile($this->getWorkbench()->getContext()->getScopeUser()->getUserDataFolderAbsolutePath() . DIRECTORY_SEPARATOR . static::CONFIG_FOLDER_IN_USER_DATA . DIRECTORY_SEPARATOR . $this->getConfigFileName(), AppInterface::CONFIG_SCOPE_USER);
        }
        
        return $config;
    }
    
    /**
     * Returns the file name for configurations of this app.
     * By default it is [vendor].[app_alias].[file_suffix].json.
     * The app will look for files with this name in all configuration folders. If your app needs a custom file name, overwrite this method.
     * Using different file suffixes allows the developer to have separate configuration files for app specific purposes.
     *
     * @param string $file_suffix
     * @return string
     */
    public function getConfigFileName($config_name = null, $file_suffix = '.config')
    {
        if (is_null($file_suffix)) {
            $file_suffix = static::CONFIG_FILE_SUFFIX;
        }
        
        if (is_null($config_name)){
            $config_name = $this->getAliasWithNamespace();
        }
        
        return $config_name . $file_suffix . static::CONFIG_FILE_EXTENSION;
    }
    
    /**
     * Returns the absolute path to the config folder of this app.
     * Overwrite this if you want your app configs to be placed somewhere else.
     *
     * @return string
     */
    protected function getConfigFolder()
    {
        return $this->getWorkbench()->filemanager()->getPathToVendorFolder() . DIRECTORY_SEPARATOR . $this->getDirectory() . DIRECTORY_SEPARATOR . static::CONFIG_FOLDER_IN_APP;
    }
    
    /**
     *
     * {@inheritdoc}
     * @see \exface\Core\Interfaces\AppInterface::getUid()
     */
    public function getUid() : ?string
    {
        if ($this->uid === null) {
            try {
                $this->getWorkbench()->model()->getModelLoader()->loadApp($this);
            } catch (AppNotFoundError $e) {
                return null;
            }
        }
        return $this->uid;
    }
    
    /**
     *
     * @param string $value
     * @return AppInterface
     */
    protected function setUid(string $value) : AppInterface
    {
        $this->uid = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getSelector()
     */
    public function getSelector() : AliasSelectorInterface
    {
        return $this->selector;
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::getContextDataDefaultScope()
     */
    public function getContextDataDefaultScope()
    {
        if (is_null($this->context_data_default_scope)) {
            $this->context_data_default_scope = ContextManagerInterface::CONTEXT_SCOPE_SESSION;
        }
        return $this->context_data_default_scope;
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::setContextDataDefaultScope()
     */
    public function setContextDataDefaultScope($scope_alias)
    {
        $this->context_data_default_scope = $scope_alias;
        return $this;
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::getContextData()
     */
    public function getContextData($scope = null)
    {
        if (is_null($scope)) {
            $scope = $this->getContextDataDefaultScope();
        }
        return $this->getWorkbench()->getContext()->getScope($scope)->getContext(DataContext::class);
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::getContextVariable()
     */
    public function getContextVariable($variable_name, $scope = null)
    {
        return $this->getContextData($scope)->getVariableForApp($this, $variable_name);
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::setContextVariable()
     */
    public function setContextVariable($variable_name, $value, $scope = null)
    {
        return $this->getContextData($scope)->setVariableForApp($this, $variable_name, $value);
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::unsetContextVariable()
     */
    public function unsetContextVariable($variable_name, $scope = null)
    {
        return $this->getContextData($scope)->unsetVariableForApp($this, $variable_name);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getTranslator()
     */
    public function getTranslator(string $locale = null) : TranslationInterface
    {
        $fallbackLocales = [
            'en_US'
        ];
        
        if ($locale !== null) {
            return new AppTranslation($locale, $this, $fallbackLocales);
        } 
        
        if ($this->translator === null) {
            $this->translator = new AppTranslation($this->getWorkbench()->getContext()->getScopeSession()->getSessionLocale(), $this, $fallbackLocales); 
        }
        
        return $this->translator;
    }
    
    /**
     *
     * {@inheritdoc}
     *
     * @see \exface\Core\Interfaces\AppInterface::getInstaller()
     * @return AppInstallerContainer
     */
    public function getInstaller(InstallerInterface $injected_installer = null)
    {
        $installerContainer = new AppInstallerContainer($this->getSelector());
        
        // Add the default app installers
        $installerContainer->addInstaller(new MetaModelInstaller($this->getSelector()));
        $installerContainer->addInstaller(new ComponentRegistryInstaller($this->getSelector()));
        $installerContainer->addInstaller(new AppDocsInstaller($this->getSelector()));
        
        // DEPRECATED! Add the injected installer if provided
        if ($injected_installer !== null) {
            $installerContainer->addInstaller($injected_installer);
        }
        
        return $installerContainer;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getLanguageDefault()
     */
    public function getLanguageDefault() : string
    {
        if ($this->defaultLanguageCode === null) {
            try {
                $this->getWorkbench()->model()->getModelLoader()->loadApp($this);
            } catch (AppNotFoundError $e) {
                $this->defaultLanguageCode = $this->getWorkbench()->getConfig()->getOption('SERVER.DEFAULT_LOCALE');
            }
        }
        return $this->defaultLanguageCode;
    }
    
    /**
     * 
     * @param string $code
     * @return AppInterface
     */
    protected function setDefaultLanguageCode(string $code) : AppInterface
    {
        $this->defaultLanguageCode = $code;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getLanguages()
     */
    public function getLanguages(bool $forceLocale = true) : array
    {
        return $this->getTranslator()->getLanguagesAvailable($forceLocale);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\TaskHandlerInterface::handle()
     */
    public function handle(TaskInterface $task): ResultInterface
    {        
        return $task->getAction()->handle($task);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getPrototypeClass()
     */
    public function getPrototypeClass(PrototypeSelectorInterface $selector) : string
    {
        $string = $selector->toString();
        switch (true) {
            case $selector->isClassname():
                // If the selector is a class name already, do nothing.
                return $string;
            case $selector->isFilepath():
                // If the selector is a path, we need to get the class from the file.
                $class = PhpFilePathDataType::findClassInVendorFile($this->getWorkbench(), $string);                
                return $class;
            case ($selector instanceof AliasSelectorInterface) && $selector->isAlias():
                // If the selector is an alias, we should see, if it matches this app.
                // If not, we delegate resolving to the app, it belongs too because
                // that app could potentially have a different resolver algorithm.
                $appAlias = $selector->getAppAlias();
                if (strcasecmp($appAlias, $this->getAliasWithNamespace()) !== 0) {
                    return $this->getWorkbench()->getApp($appAlias)->getPrototypeClass($selector);
                } else {
                    $appAlias = $this->getAliasWithNamespace();
                }
                $componentAlias = substr($string, (strlen($appAlias)+1));
                $subfolder = $this->getPrototypeClassSubNamespace($selector);
                $classSuffix = $this->getPrototypeClassSuffix($selector);
                $class = str_replace(
                    AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER, 
                    ClassSelectorInterface::CLASS_NAMESPACE_SEPARATOR, 
                    $appAlias
                        . ClassSelectorInterface::CLASS_NAMESPACE_SEPARATOR 
                        . $subfolder 
                        . ClassSelectorInterface::CLASS_NAMESPACE_SEPARATOR 
                        . $componentAlias 
                        . $classSuffix
                );
                return $class;
        }
    }
    
    /**
     * 
     * @param PrototypeSelectorInterface $selector
     * @return string
     */
    protected function getPrototypeClassSuffix(PrototypeSelectorInterface $selector) : string
    {
        switch (true) {
            case $selector instanceof DataTypeSelectorInterface:
                return 'DataType';
        }
        return '';
    }
    
    /**
     * 
     * @param PrototypeSelectorInterface $selector
     * @return string
     */
    protected function getPrototypeClassSubNamespace(PrototypeSelectorInterface $selector) : string
    {
        switch (true) {
            case $selector instanceof ActionSelectorInterface:
                return 'Actions';
            case $selector instanceof BehaviorSelectorInterface:
                return 'Behaviors';
            case $selector instanceof ContextSelectorInterface:
                return 'Contexts';
            case $selector instanceof DataConnectorSelectorInterface:
                return 'DataConnectors';
            case $selector instanceof DataTypeSelectorInterface:
                return 'DataTypes';
            case $selector instanceof FacadeSelectorInterface:
                return 'Facades';
            case $selector instanceof FormulaSelectorInterface:
                return 'Formulas';
            case $selector instanceof ModelLoaderSelectorInterface:
                return 'ModelLoaders';
            case $selector instanceof PermalinkSelectorInterface:
                return 'Permalinks';
            case $selector instanceof QueryBuilderSelectorInterface:
                return 'QueryBuilders';
            case $selector instanceof WidgetSelectorInterface:
                return 'Widgets';
            case $selector instanceof CommunicationMessageSelectorInterface:
                return 'Communication\\Messages';
        }
        return '';
    }

    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::get()
     */
    public function get($selectorOrString, $selectorClass = null, array $constructorArguments = null)
    {
        if ($selectorOrString instanceof SelectorInterface) {
            $selector = $selectorOrString;
            $selectorString = $selector->toString();
            $selectorClass = get_class($selector);
        } elseif ($selectorClass !== null) {
            $selectorString = $selectorOrString;
            $selector = null;
        } else {
            throw new UnexpectedValueException('Cannot get component ' . $selectorOrString . ' from app ' . $this->getAliasWithNamespace() . ': invalid selector or missing type!');
        }
        
        if ((! array_key_exists($selectorString, $this->selector_cache)) || (! array_key_exists($selectorClass, $this->selector_cache[$selectorString]))) {
            // has() will cache the class
            $has = false;
            // FilePathDataType::findPathCaseInsensitive('exface/core/Formulas/USER.php', $this->getWorkbench()->filemanager()->getPathToVendorFolder(), '/', false);
            if ($selector !== null) {
                $has = $this->has($selector);
            } else {
                $has = $this->has($selectorString, $selectorClass);
            }
            if ($has === false) {
                $type = $selector !== null ? ucfirst($selector->getComponentType()) : $selectorClass;
                throw new AppComponentNotFoundError($type . ' "' . $selectorOrString . '" not found in app ' . $this->getAliasWithNamespace());
            }
        }
        
        $cache = $this->selector_cache[$selectorString][$selectorClass];
        if ($cache !== null) {
            $selector = $cache['selector'];
            $class = $cache['class'] ?? null;
            $instance = $cache['instance'] ?? null;
            if ($instance !== null) {
                return $instance;
            }
            if ($class !== null) {
                if ($constructorArguments === null) {
                    return new $class($selector);
                } else {
                    $reflector = new \ReflectionClass($class);
                    return $reflector->newInstanceArgs($constructorArguments);
                }
            } else {
                $instance = $this->loadFromModel($selector);
                if ($instance === null) {
                    throw new AppComponentNotFoundError(ucfirst($selector->getComponentType()) . ' "' . $selector->toString() . '" not found in app ' . $this->getAliasWithNamespace());
                }
                return $instance;
            }
        }
        
        $type = $selectorOrString instanceof SelectorInterface ? ucfirst($selectorOrString->getComponentType()) : '';
        throw new AppComponentNotFoundError($type . ' "' . $selectorOrString . '" not found in app ' . $this->getAliasWithNamespace());
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::has()
     */
    public function has($selectorOrString, $selectorClass = null)
    {
        if ($selectorOrString instanceof SelectorInterface) {
            $selector = $selectorOrString;
            $selectorString = $selector->toString();
            $selectorClass = get_class($selector);
        } elseif ($selectorClass !== null) {
            $selectorString = $selectorOrString;
            $selector = SelectorFactory::createFromString($this->getWorkbench(), $selectorOrString, $selectorClass);
        } else {
            throw new UnexpectedValueException('Cannot get component ' . $selectorOrString . ' from app ' . $this->getAliasWithNamespace() . ': invalid selector or missing type!');
        }
        
        if ((array_key_exists($selectorString, $this->selector_cache)) && (array_key_exists($selectorClass, $this->selector_cache[$selectorString]))) {
            return true;
        }
        
        try {
            $class = $this->getPrototypeClass($selector);
            if (class_exists($class)){
                $this->selector_cache[$selectorString][$selectorClass] = ['selector' => $selector, 'class' => $class];
                return true;
            } else {
                $instance = $this->loadFromModel($selector);
                if ($instance !== null) {
                    $this->selector_cache[$selectorString][$selectorClass] = ['selector' => $selector, 'instance' => $instance];
                    return true;
                } else {
                    // FORMULAS: Double-chek if it is a path, but incorrect case, for formula selectors because formulas
                    // are often written UPPERCASED.
                    if ($selectorClass === FormulaSelector::class) {
                        try {
                            $path = str_replace(
                                    ClassSelectorInterface::CLASS_NAMESPACE_SEPARATOR,
                                    FileSelectorInterface::NORMALIZED_DIRECTORY_SEPARATOR,
                                    $class
                                ) . '.' . FileSelectorInterface::PHP_FILE_EXTENSION;
                            $path = FilePathDataType::findPathCaseInsensitive($path, $this->getWorkbench()->filemanager()->getPathToVendorFolder(), FileSelectorInterface::NORMALIZED_DIRECTORY_SEPARATOR);
                            $class = PhpFilePathDataType::findClassInVendorFile($this->getWorkbench(), $path);
                            $this->selector_cache[$selectorString][$selectorClass] = ['selector' => $selector, 'class' => $class];
                            return true;
                        } catch (FileNotFoundError $e) {
                            return false;
                        }
                    }
                    return false;
                }
            }
        } catch (NotFoundExceptionInterface $e) {
            return false;
        } catch (\Throwable $e) {
            throw new LogicException('Cannot check if ' . $selector->getComponentType() . ' exists in app ' . $this->getAliasWithNamespace() . ': cannot load prototype class for selector "' . $selectorString . '" of class "' . $selectorClass . '"!', null, $e);
        }
        
        return false;
    }
    
    /**
     * 
     * @param SelectorInterface $selector
     * @throws AppComponentNotFoundError
     * @return object|NULL
     */
    protected function loadFromModel(SelectorInterface $selector) : ?object
    {
        switch (true) {
            case $selector instanceof DataTypeSelectorInterface:
                return $this->getWorkbench()->model()->getModelLoader()->loadDataType($selector);
            // TODO add loading other things like actions here too. Currently they are being loaded
            // directly in their factories. It would be nicer to load them here to give app developers
            // the freedom to use their own loading logic for certain selectors
        }
        return null;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getAction()
     */
    public function getAction(ActionSelectorInterface $selector, WidgetInterface $sourceWidget = null) : ActionInterface
    {
        $class = $this->getPrototypeClass($selector);
        if (class_exists($class) === false) {
            switch (true) {
                case $selector->isAlias() : $selectorDescr = 'with alias '; break;
                case $selector->isClassname() : $selectorDescr = 'with class name '; break;
                case $selector->isFilepath() : $selectorDescr = 'with file path '; break;
            }
            throw new ActionNotFoundError('Action ' . $selectorDescr . '"' . $selector->toString() . '" not found!');
        }
        return new $class($this, $sourceWidget);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AliasInterface::getAlias()
     */
    public function getAlias()
    {
        return StringDataType::substringAfter($this->getAliasWithNamespace(), AliasSelectorInterface::ALIAS_NAMESPACE_DELIMITER);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\iCanBeConvertedToUxon::exportUxonObject()
     */
    public function exportUxonObject()
    {
        return new UxonObject([
            'UID' => $this->getUid(),
            'ALIAS' => $this->getAliasWithNamespace(),
            'NAME' => $this->getName(),
            'DEFAULT_LANGUAGE_CODE' => $this->getLanguageDefault()
        ]);
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::getName()
     */
    public function getName() : string
    {
        if ($this->name === null) {
            try {
                $this->getWorkbench()->model()->getModelLoader()->loadApp($this);
            } catch (AppNotFoundError $e) {
                $this->name = '';
            }
        }
        return $this->name;
    }
    
    /**
     * 
     * @param string $value
     * @return AppInterface
     */
    protected function setName(string $value) : AppInterface
    {
        $this->name = $value;
        return $this;
    }
    
    /**
     * 
     * {@inheritDoc}
     * @see \exface\Core\Interfaces\AppInterface::isInstalled()
     */
    public function isInstalled() : bool
    {
        try {
            $this->getWorkbench()->model()->getModelLoader()->loadApp($this);
            return true;
        } catch (AppNotFoundError $e) {
            return false;
        }
    }
}