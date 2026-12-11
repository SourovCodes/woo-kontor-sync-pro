# Kontor category update API

## Request

```
POST {api_base_url}/upsert
Content-Type: application/json
x-api-key: <your key>
```

```json
{
  "name": "categories",
  "meta": { "userId": "<your user id>" },
  "params": {
    "shopid": "<shop guid>",
    "overwrite_all": false,
    "categories": [
      { "katid": "100", "katidparent": "",    "katname": "Toys" },
      { "katid": "101", "katidparent": "100", "katname": "Puzzles" }
    ]
  }
}
```

| Field | Notes |
|---|---|
| `name` | Always `"categories"`. |
| `meta.userId` | Required, but not checked. |
| `params.shopid` | The shop whose categories are written. Other shops are not affected. |
| `params.overwrite_all` | `false` or `true`. See below. |
| `params.categories` | The categories to write. |
| `katid` | Category ID. Matches an existing category, or creates a new one. |
| `katidparent` | The parent's `katid`, or empty for a top-level category. |
| `katname` | Display name, stored exactly as sent. |

## `overwrite_all`

| Value | What happens |
|---|---|
| `false` | Adds or updates. A new `katid` is added. An existing `katid` gets the name and parent you sent. Categories not in the list stay as they are. |
| `true` | Replaces. The shop's category tree becomes exactly the list you sent, and every category not in the list is deleted. **An empty list deletes all of the shop's categories.** |

Deleted categories may also lose their product assignments.

## Response

```json
{
  "success": true,
  "message": "Operation completed successfully",
  "meta": { "rowCount": 1, "totalCount": null },
  "data": [ { "Column1": "<shop guid>", "Column2": false } ],
  "errorCode": null
}
```

`Column1` is the shop ID and `Column2` the `overwrite_all` value that was used. The response does not
say which categories were added, changed or deleted. To check the result, read the tree back.

## Reading the tree back

```json
{ "entity": "categories", "filter": { "shopid": "<shop guid>" } }
```

sent to `POST {api_base_url}/search` returns every category of the shop as `Katid`, `Katidparent` and
`Katname`. Names can come back HTML-encoded (`Toys &amp; Games`). Send them back exactly as received,
or the stored name changes.

## Tips

- With `overwrite_all: true`, always send the complete tree, and never an empty list.
- Read the tree before a replace, so it can be restored with another replace if something goes wrong.
