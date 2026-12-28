-- Migration: 027 - Basis Solusi: visibilitas artikel (semua user / tim divisi)
-- visibility:
--   'all'      -> terlihat oleh semua user yang login (default; artikel lama tetap sama)
--   'division' -> hanya user pada divisi target (division); admin tetap melihat semua
-- Link bagikan publik hanya berlaku untuk artikel 'all'.
-- Idempoten, aman dijalankan ulang (IF NOT EXISTS).

ALTER TABLE kb_articles ADD COLUMN IF NOT EXISTS visibility VARCHAR(20) NOT NULL DEFAULT 'all';
ALTER TABLE kb_articles ADD COLUMN IF NOT EXISTS division VARCHAR(100) NULL;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'kb_articles'::regclass
          AND conname = 'kb_articles_visibility_check'
    ) THEN
        ALTER TABLE kb_articles
            ADD CONSTRAINT kb_articles_visibility_check
            CHECK (visibility IN ('all', 'division'));
    END IF;
END $$;

CREATE INDEX IF NOT EXISTS idx_kb_visibility_division ON kb_articles(visibility, division);
