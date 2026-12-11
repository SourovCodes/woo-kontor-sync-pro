# Kontor product search API

## Request

```
POST {api_base_url}/search
Content-Type: application/json
x-api-key: <your key>
```

```json
{
  "entity": "products",
  "paging": { "skip": 0, "take": 200 },
  "filter": {
    "shoptype": "B2C",
    "herstellerids": "084,112",
    "shopid": "<shop guid>"
  }
}
```

| Field | Notes |
|---|---|
| `entity` | Always `"products"`. |
| `paging.skip` | How many articles to skip. |
| `paging.take` | Page size, maximum 2000. |
| `filter.shoptype` | Optional. `B2B`, `B2C` or `EDU`. Returns the article details for that shop type. All three prices are returned whatever the shop type. |
| `filter.herstellerids` | Optional. Only these manufacturers, as one comma-separated string. |
| `filter.shopid` | Optional. Limits `Categories` to that shop's categories. |

## Response

```json
{
  "success": true,
  "message": "",
  "meta": { "rowCount": 200, "totalCount": 4386 },
  "data": [ { "Artnr": "AB12", "Bez1": "..." } ],
  "errorCode": null
}
```

### Article fields

| Field | Description |
|---|---|
| `Artnr` | Article number (unique) |
| `Shoptitel` | Shop title (may be empty) |
| `Bez1` | Article name |
| `Kurztext` | Short description (HTML) |
| `Langtext` | Long description (HTML) |
| `Shoptype` | Shop type the details are for |
| `Lagerbestand` | Stock level |
| `Gewnetto` | Net weight |
| `Artean` | EAN (not always unique) |
| `Mpn` | Manufacturer part number |
| `Hersteller` | Manufacturer name |
| `Herstellerid` | Manufacturer ID (a string, may have leading zeros) |
| `price_b2b` | B2B price |
| `price_b2c` | B2C price |
| `price_edu` | EDU price |
| `Ws_aktiv` | `true` if the article is enabled for the webshop |
| `Verkaufsmenge` | Minimum sales quantity, or `null` |
| `Verkaufsmenge_staffel` | Sales quantity step, or `null` |
| `Categories` | Category IDs |
| `MainImageURL` | Main image filename |
| `ImageURL_1` … `ImageURL_9` | Gallery image filenames |

Image fields hold filenames only, not full URLs.

## Paging

Keep requesting until a page comes back empty. Add the number of rows you received to `skip`
each time.

## Errors

On failure, `success` is `false` and `errorCode` names the problem. For example, a wrong key
returns HTTP 401 with `ERR-401-INVALID-API-KEY`. `message` is in German.
