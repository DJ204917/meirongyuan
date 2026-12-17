CREATE TABLE IF NOT EXISTS store_catalog_override (
    store_id INT UNSIGNED NOT NULL,
    resource VARCHAR(24) COLLATE utf8mb4_bin NOT NULL,
    record_id INT UNSIGNED NOT NULL,
    fields JSON NOT NULL,
    PRIMARY KEY (store_id, resource, record_id),
    CONSTRAINT fk_override_store FOREIGN KEY (store_id) REFERENCES sys_store (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
