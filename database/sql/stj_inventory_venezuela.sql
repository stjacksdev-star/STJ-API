-- Ejecutar en la base de test de stj-api con Venezuela activa y ve_categories configurado.
START TRANSACTION;

INSERT INTO stj_inventory_source_rules
    (isr_country_code, isr_scope, isr_source, isr_fallback_source, isr_is_active, isr_notes, isr_created_at, isr_updated_at)
SELECT 'VE', rules.scope, rules.source, rules.fallback_source, 1, rules.notes, NOW(), NOW()
FROM stj_paises AS country
CROSS JOIN (
    SELECT 'product_list' AS scope, 'local_inventory' AS source, NULL AS fallback_source,
           'Catalogo y selector de tallas desde stj_inventario' AS notes
    UNION ALL
    SELECT 'product_detail', 'external_api', 'local_inventory',
           'Disponibilidad por sucursal desde la API de Venezuela con respaldo local'
) AS rules
WHERE UPPER(country.pai_codigo) = 'VE' AND country.pai_estado = 'ACTIVO'
ON DUPLICATE KEY UPDATE
    isr_source = VALUES(isr_source),
    isr_fallback_source = VALUES(isr_fallback_source),
    isr_is_active = VALUES(isr_is_active),
    isr_notes = VALUES(isr_notes),
    isr_updated_at = NOW();

INSERT INTO stj_inventory_sync_countries
    (isc_country_id, isc_enabled, isc_endpoint_profile, isc_batch_size,
     isc_next_product_id, isc_cycle_number, isc_created_at, isc_updated_at)
SELECT country.pai_id, 1, 've_categories', 100, 0, 1, NOW(), NOW()
FROM stj_paises AS country
WHERE UPPER(country.pai_codigo) = 'VE' AND country.pai_estado = 'ACTIVO'
ON DUPLICATE KEY UPDATE
    isc_enabled = VALUES(isc_enabled),
    isc_endpoint_profile = VALUES(isc_endpoint_profile),
    isc_updated_at = NOW();

COMMIT;
