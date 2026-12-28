-- Migration: 026 - Transfer dua arah tiket <-> Change Request
-- Menambah tautan sumber/tujuan agar riwayat transfer terlacak dari kedua sisi:
--   - change_requests.source_ticket_id -> tiket asal (untuk CR hasil transfer tiket)
--   - tickets.source_cr_id             -> CR asal   (untuk tiket hasil transfer CR)
-- Record asal TIDAK dihapus: statusnya diubah menjadi closed + catatan history.
-- Unique partial index mencegah satu record punya lebih dari satu hasil transfer
-- (sekaligus pengaman double-submit / race condition).
-- Idempoten, aman dijalankan ulang (IF NOT EXISTS).

ALTER TABLE change_requests
    ADD COLUMN IF NOT EXISTS source_ticket_id INTEGER REFERENCES tickets(id) ON DELETE SET NULL;

ALTER TABLE tickets
    ADD COLUMN IF NOT EXISTS source_cr_id INTEGER REFERENCES change_requests(id) ON DELETE SET NULL;

-- Satu tiket sumber hanya boleh menghasilkan satu CR.
CREATE UNIQUE INDEX IF NOT EXISTS idx_cr_source_ticket_unique
    ON change_requests(source_ticket_id) WHERE source_ticket_id IS NOT NULL;

-- Satu CR sumber hanya boleh menghasilkan satu tiket.
CREATE UNIQUE INDEX IF NOT EXISTS idx_ticket_source_cr_unique
    ON tickets(source_cr_id) WHERE source_cr_id IS NOT NULL;
