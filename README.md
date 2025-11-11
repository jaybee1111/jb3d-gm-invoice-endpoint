# JB3D – GM Invoice Endpoint (MU plugin)

A WordPress MU plugin that generates or fetches German Market invoice PDFs
and exposes a REST endpoint:

`POST /wp-json/jb3d/v1/invoice/generate`

Authentication:  
Header `X-JB3D-Secret: <secret>` — stored only in `wp-config.php`.

## Example usage
```bash
curl -s -X POST "https://jb3d-druck.de/wp-json/jb3d/v1/invoice/generate" \
  -H "X-JB3D-Secret: YOUR_SECRET" \
  -d "order_id=1922"


