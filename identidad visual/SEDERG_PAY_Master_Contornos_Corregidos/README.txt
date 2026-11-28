Isotipo generado desde `sedergpay.png`, el arte aprobado de Stage 4. El PNG
aprobado también queda encapsulado en `_raster_embedded_backup/` como referencia
de origen; los SVG de esta carpeta son contornos vectoriales, no imágenes
incrustadas.

Los contornos se segmentan por familia de color (azul y rojo), se trazan con
potrace y se normalizan al viewBox 145x120 sin deformar la proporción. Los
degradados de `isotipo_master.svg` se muestrean del propio PNG. Las variantes
`isotipo_azul.svg`, `isotipo_blanco.svg`, `isotipo_gris.svg` e
`isotipo_negro.svg` usan los mismos contornos con un único color.

Regeneración: `python frontend/scripts/generate_brand_paths.py`.
Se recomienda revisión vectorial manual antes de usarlos como master gráfico
definitivo para impresión o marca registrada.
