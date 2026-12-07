# Messages for PostgreSQL trigger errors

When a PostgreSQL trigger prevents an operation, it can display an ExFace message instead
of a generic database error. The message can be translated and can contain values provided
by the trigger.

## 1. Create a message

Create a message on the **Messages** page and assign it to the appropriate app. Give it a
code, for example `INVALID-VALUE`, and a clear title such as:

> The value "[#value#]" is not allowed.

Add a hint or description if helpful, and provide translations for the languages used in
the app. Message codes may contain uppercase letters, digits and hyphens.

## 2. Add placeholders

Placeholders insert values into the message. In the example above, `[#value#]` will be
replaced by the value supplied by the trigger. Placeholders can also be used in the hint
and description.

Use the same placeholder names in all translations. The trigger must supply a string value
for every placeholder used in the message. Placeholder values are not filled automatically.

## 3. Configure the trigger

Configure the PostgreSQL trigger function to return the message code and placeholder values
in the `DETAIL` field. For the message above, an exception can contain:

```sql
RAISE EXCEPTION 'Invalid value'
    USING ERRCODE = 'check_violation',
          DETAIL = jsonb_build_object(
              'exface', jsonb_build_object(
                  'message_code', 'INVALID-VALUE',
                  'parameters', jsonb_build_object(
                      'value', 'example'
                  )
              )
          )::text;
```

Replace `example` with the actual value to display. The parameter name `value` must match
the placeholder name `[#value#]`. For SQL `NULL`, provide a deliberate string value, for
example with `COALESCE(value, '')`.

The `message_code` is required. `parameters` may be omitted when no placeholders are used;
otherwise it must be a JSON object containing string values. The same `exface` object can
also be returned as the entire primary exception message; `DETAIL` is checked first.
Attach the function to the relevant table with `CREATE TRIGGER`.

## 4. Test the message

Perform an operation that causes the trigger to raise the error. Check that the expected
message and values are displayed, including translations, hints and descriptions where used.

If the message cannot be loaded or rendered, the problem is logged and the normal error is
displayed instead. Message loading takes place before transaction rollback; an independently
available model connection is needed if the original PostgreSQL transaction has been aborted.

Exception details and placeholder values can appear in the user interface or logs. Do not
include sensitive information unless it is appropriate for both.
