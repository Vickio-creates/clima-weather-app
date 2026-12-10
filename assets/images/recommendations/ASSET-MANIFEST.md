# Weather Assistant recommendation image manifest

Status: **all 14 approved local WebP assets are present and path-verified**. Origin: **AI-generated**, supplied and approved by the project owner. Their file format, dimensions, and mapping were verified locally; image provenance was recorded from the owner's statement rather than inferred from file metadata.

The images are square 320 × 320 WebP files with clean backgrounds suitable for `object-fit: contain`. The frontend references only these fixed local paths and retains its Lucide fallback if an asset cannot load.

| Visual ID | File | Existing recommendation item | Intended use |
| --- | --- | --- | --- |
| `waterproof_outerwear` | `outerwear/waterproof_outerwear.webp` | A waterproof jacket or coat | Existing waterproof-clothing advice for supported wet forecast/current conditions |
| `heavy_coat` | `outerwear/heavy_coat.webp` | A heavy coat | Existing very-cold temperature clothing rule |
| `warm_jacket` | `outerwear/warm_jacket.webp` | A warm jacket | Existing cold-weather and cold-sensitivity clothing rules |
| `light_jacket` | `outerwear/light_jacket.webp` | A light jacket or cardigan | Existing mild-weather clothing rule |
| `warm_sweater` | `clothing/warm_sweater.webp` | A warm mid-layer | Existing warm-clothing preference rule |
| `thermal_layers` | `clothing/thermal_layers.webp` | An extra warm layer or warm layers | Existing cold-sensitivity and very-cold clothing rules |
| `comfortable_trousers` | `clothing/comfortable_trousers.webp` | Comfortable trousers or another preferred lower-body option | Existing cold/mild/warm temperature clothing rules |
| `lightweight_trousers` | `clothing/lightweight_trousers.webp` | Lightweight trousers or another comfortable lower-body option | Existing heat-sensitive and hot-weather clothing rules |
| `breathable_top` | `clothing/breathable_top.webp` | A light, breathable or breathable lightweight top | Existing heat-sensitive and hot-weather clothing rules |
| `lightweight_top` | `clothing/lightweight_top.webp` | A lightweight top | Existing light-clothing preference rule |
| `t_shirt` | `clothing/t_shirt.webp` | A T-shirt or other light top | Existing warm-weather clothing rule |
| `closed_shoes` | `footwear/closed_shoes.webp` | Closed shoes | Existing cold-weather clothing rules |
| `everyday_footwear` | `footwear/everyday_footwear.webp` | Comfortable everyday footwear | Existing mild and warm temperature clothing rules |
| `umbrella` | `accessories/umbrella.webp` | An umbrella | Existing rain-preparation rules that explicitly recommend carrying an umbrella |

The engine does not currently return structured items for jeans, shorts, running shoes, boots, sandals, scarves, gloves, hats, sunglasses, or water bottles. Those proposed asset ideas are therefore intentionally excluded from the fixed visual map and do not create new recommendation rules.
