-- Required by Better Auth 1.7 (developer copy; production runs the Rails
-- migration 20261223000001_add_created_at_to_auth_invitation).
ALTER TABLE auth.invitation ADD COLUMN IF NOT EXISTS created_at timestamptz NOT NULL DEFAULT NOW();
