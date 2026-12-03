# Translatable PostgreSQL trigger errors

PostgreSQL triggers can reference a model message and provide values for its placeholders.
The message must exist in the metamodel and be available in the user's language. For example,
define message `INVALID-VALUE` with the title
`The value "[#value#]" is not allowed.`
Use the same placeholder names in its translations, hint and description.

The trigger supplies an `exface` object in the PostgreSQL `DETAIL` diagnostic field:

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

Attach the function to the relevant table using `CREATE TRIGGER`. Both the exception message
and detail are database diagnostics: do not include sensitive information in them or in
placeholder values unless it is appropriate for the user and for logs.

The contract is:

- `message_code` is required and contains only uppercase letters, digits and hyphens.
- `parameters` is optional and, if present, must be a JSON object with string values.
  Supply a value for every placeholder used by the message's translated title, hint and
  description. Use `COALESCE(value, '')` or another deliberate representation for SQL NULL.
- The same `exface` object can alternatively be returned as the entire primary exception
  message. `DETAIL` is preferred; it is checked first.
- The message's code, translated fields and substituted values are passed through the error
  response. The original PostgreSQL exception remains available for diagnostics.
- Unrelated errors use the existing error handling. Invalid JSON, an invalid or unknown code,
  missing parameters or a message-loading failure are logged and fall back to the existing
  error message; they do not replace the original database error.

Message loading must be possible after the database error. In particular, if the model loader
uses the same PostgreSQL transaction, an aborted transaction can prevent the message from
loading; use an independently available model connection or handle transaction rollback before
loading the message.
