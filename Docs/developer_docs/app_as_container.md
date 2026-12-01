# The app as a dependency container

As described in the [metamodel section](../Metamodel/App_metamodel.md), an app contains everything needed for a meaningfull application to run on the plattform. So, from the point of view of a developer, it is nothing else than an installable package with it's own dependency container allowing code from outside to access it's functionality in a standardized way.

## Structure of an app

Just like all autoloadable PHP packages, an app is located in a vendor folder within the installation. How this folder is organized internally is completely up to the app developer. The only requirement is, that there either must be a class implementing the <code>AppInterface</code> named after the app with the suffix "App" (e.g. <code>exface\Core\CoreApp</code>) or the base app implementation will be used and, thus, the folder structure must be compatible with it - see below.

## Dependency injection container

The app class described above is a dependency container and is compilant to the [PSR-11](https://www.php-fig.org/psr/psr-11/) standard. It provieds access to all services or components offered by the app via it's <code>get($selector)</code> method. In addition to the PSR-11 standard, requested dependencies can be identified no only by strings, but also by [selectors](selectors.md). 

In addition to the generic getter, the <code>AppInterface</code> defines a couple of mandatory services, every app must offer: e.g. translation (<code>AppInterface::getTranslator()</code>), configuration (<code>AppInterface::getConfig()</code>), etc.

How exaclty the container finds the requested dependencies and how they actually work is completely up to the app developer. Keep in mind, however, that the UIs of the model designer expect to find model [prototypes](../Metamodel/prototypes.md) like actions, behaviors, etc. in the default folders (see below). Prototypes placed otherwere will not be listed automatically. Other components can be relocated freely.

## Built-in base app

To simplify the development of apps, there is a built-in app class available, which is automatically used if an app does not have it's own app implementation. The base app follows our [recommended folder structure](Folder_structure.md).

## Difference between apps and "ordinary" PHP packages

Every app can be exported as a composer-compatible PHP package and, thus, can be put in a versioning system (like git), published in a cataloge (like packagist.org), etc. App packages are handled by all these tools no different than other packages. The magic starts, once the app is installed on a workbench: then it's metamodel is extracted and it is ready to 