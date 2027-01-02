# UXON prototypes

> <form method="get" target="_self" style="display: flex; flex-wrap: wrap; align-items: center; gap: 1rem;">
>   <label style="display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;">
>     <span>Component type:</span>
>     <input id="component" name="component" type="text" placeholder="action" required>
>   </label>
>   <label style="display: inline-flex; flex-wrap: wrap; align-items: center; gap: 0.5rem;">
>     <span>Search:</span>
>     <input id="search_query" name="search_query" type="text" placeholder="ReadData" required>
>   </label>
>   <button type="submit">Search prototypes</button>
> </form>

Search the installed UXON prototypes by alias (without namespace) and component type, for example `action`, `behavior`, or `data_type`. Searches use the [component registry](../developer_docs/Component_registry.md). Select a result to view its prototype documentation. Up to 50 results are shown; refine the search for more specific results.

> [!NOTE]
> The search form only works on an installed workbench. It will not work when browsing documentation in third-party tools (e.g. on GitHub).

Direct links using `UXON_prototypes.md?selector=...` still open prototype documentation. The selector can be a PHP class name or a vendor-relative PHP file path.