-- RENCILLE IMS — update 0002: item images (docs/DATABASE.md Section 12).
--
-- Adds two optional columns to inventory_items:
--   image_url   an image address (http:// or https://) typed by the administrator, or
--   image_file  the name of a picture uploaded from the computer, kept in storage/item-images.
-- An item has at most one of the two. Every existing item keeps all its data and simply has no image (both NULL).
-- No other table and no stock, price or costing data changes. The daily account's rights cover the new columns
-- already (they are granted per table).
--
-- Applied by tools\setup.bat (after a backup, when the database holds items) and when a backup of version 0001 is
-- restored. database/schema.sql builds the same table for a new installation: the columns follow compatibility_notes
-- and the three checks follow ck_items_archived_empty, in this order, so both give the same CREATE TABLE.

ALTER TABLE inventory_items
  ADD COLUMN image_url  VARCHAR(1000) NULL AFTER compatibility_notes,
  ADD COLUMN image_file VARCHAR(40)   CHARACTER SET ascii COLLATE ascii_bin NULL AFTER image_url,
  ADD CONSTRAINT ck_items_image_one  CHECK (image_url IS NULL OR image_file IS NULL),
  ADD CONSTRAINT ck_items_image_url  CHECK (image_url IS NULL OR image_url REGEXP '^https?://'),
  ADD CONSTRAINT ck_items_image_file CHECK (image_file IS NULL OR CAST(image_file AS BINARY) REGEXP '^[0-9a-f]{32}[.](jpg|png|webp)$');

INSERT INTO schema_migrations (version) VALUES ('0002');
