# Separa pergunta de cliente ("customer") de pergunta criada pela loja
# ("store": importação em lote / geração por IA). O widget usa isso para
# mostrar as da loja como "Dúvida frequente", sem nome nem data inventados.
class AddSourceToQuestions < ActiveRecord::Migration[8.0]
  def up
    add_column :questions, :source, :string, null: false, default: "customer"
    execute "ALTER TABLE questions ADD CONSTRAINT questions_source_check CHECK (source IN ('customer','store'))"

    # Backfill: perguntas criadas já respondidas no mesmo instante e sem
    # e-mail de quem perguntou vieram de importação/IA, não de cliente.
    execute <<~SQL
      UPDATE questions
         SET source = 'store'
       WHERE author_email IS NULL
         AND answer IS NOT NULL
         AND (answered_at IS NULL OR ABS(EXTRACT(EPOCH FROM (answered_at - created_at))) < 120)
    SQL
  end

  def down
    execute "ALTER TABLE questions DROP CONSTRAINT IF EXISTS questions_source_check"
    remove_column :questions, :source
  end
end
