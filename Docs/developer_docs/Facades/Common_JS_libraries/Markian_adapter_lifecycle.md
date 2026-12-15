# Markian adapter lifecycle

`MarkianAdapter.mount()` (`Facades/AbstractAjaxFacade/js/markian/MarkianAdapter.js`) is the
only place where facades create Markian editors and viewers. The adapter owns the mount
inside the host element, its readiness, queued values, disabled state, resize observation
and disposal. Facade elements must not initialize Markian on the same host themselves.

## Lifecycle

1. `mount()` creates the editor or viewer and returns a handle. The handle is also stored
   as `host._exfMarkian`. Mounting again on the same host destroys the previous handle first.
2. Until `handle.ready` resolves, `set()` and `setDisabled()` are queued and `get()` returns
   the queued value.
3. The handle is destroyed by `handle.destroy()` or automatically when the host element
   leaves the document, e.g. when a dialog is closed or a parent is removed. Destroying
   removes `host._exfMarkian`, so code that looks the handle up on every access never
   sees a dead handle.

## Keeping a draft when the host is removed

Some host frameworks keep their element object after removing its DOM and render it again
later. A native UI5 control in a closed dialog is an example. Such an element holds its own
reference to the handle, which the adapter has destroyed by then. Reading it throws
`Markian instance has been destroyed`.

Pass a callback as the sixth argument of `mount()` to handle this case:

```javascript
oHandle = MarkianAdapter.mount(domHost, oOptions, false, sMermaidSource, bAllowImages, function (sDraft, oDetachedHandle) {
    if (oHandle !== oDetachedHandle) return;
    sSavedDraft = sDraft;
    oHandle = null;
});
```

| Situation | Callback |
| --- | --- |
| Host leaves the document | Called once, asynchronously, before the handle is destroyed |
| Host is removed and re-added in the same task | Not called, the handle stays alive |
| `handle.destroy()` is called explicitly | Not called |
| `mount()` is called again on the same host | Not called for the replaced handle |
| `handle.get()` throws during detach | Called with the initial or last queued value |
| Callback throws | The handle is destroyed anyway, the error reaches `window.onerror` |

The callback receives the current Markdown and the handle that is about to be destroyed.
Compare the handle with the one you hold, drop your reference, remember the draft and mount
a new editor with that draft the next time the element is rendered. The UI5 control
`exface.ui5Custom.Markdown` is the reference implementation.

Facade elements that call `MarkianAdapter.mount()` through `MarkianTrait` and look up
`host._exfMarkian` on every access need no callback. Their value getter returns an empty
string after the host has left the document, so they cannot keep a draft across a detach.

## Tests

`Tests/Playwrite/markian.spec.js` in the JEasyUIFacade tests the adapter contract. The
UI5Facade regression `Tests/JavaScript/UI5Markdown.mjs` covers closing and reopening a
dialog with a UI5 control.
