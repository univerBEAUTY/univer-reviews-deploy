# Better Auth 1.7 checks its schema when it starts and refuses to sign anyone in
# while `invitation.createdAt` is missing. Mirrored in apps/admin
# (src/lib/db/schema.ts and migrations/0002_invitation_created_at.sql).
class AddCreatedAtToAuthInvitation < ActiveRecord::Migration[8.0]
  def up
    execute "ALTER TABLE auth.invitation ADD COLUMN IF NOT EXISTS created_at timestamptz NOT NULL DEFAULT NOW()"
  end

  def down
    execute "ALTER TABLE auth.invitation DROP COLUMN IF EXISTS created_at"
  end
end
