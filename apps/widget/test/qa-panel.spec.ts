import { describe, it, expect, beforeAll, vi } from 'vitest'

const QUESTIONS = [
  { id: 'c1', source: 'customer', body: 'Posso usar depois da progressiva?', author_name: 'Ana', answer: 'Sim, no cabelo seco.', answered_at: '2026-12-11T15:00:00Z', helpful_count: 0, created_at: '2026-12-11T12:00:00Z' },
  ...Array.from({ length: 8 }, (_, i) => ({ id: `s${i}`, source: 'store', body: i === 2 ? 'Funciona em cabelo com química?' : `Dúvida ${i}`, author_name: null, answer: `Resposta ${i}`, answered_at: null, helpful_count: 0, created_at: null })),
]
const calls: string[] = []

beforeAll(async () => {
  globalThis.fetch = vi.fn(async (url: string | URL, opts?: RequestInit) => {
    const u = String(url)
    calls.push(`${opts?.method || 'GET'} ${u}`)
    if (u.includes('/public/questions/')) {
      if (opts?.method === 'POST') return new Response(JSON.stringify({ data: { id: 'n' } }), { status: 201 })
      return new Response(JSON.stringify({ data: QUESTIONS }), { status: 200 })
    }
    if (u.includes('/summary/')) return new Response(JSON.stringify({ data: { avg_rating: 5, total_reviews: 1, rating_distribution: [] } }), { status: 200 })
    return new Response(JSON.stringify({ data: [], meta: { total: 0 } }), { status: 200 })
  }) as unknown as typeof fetch
  await import('../src/widget')
})

const tick = (ms = 30) => new Promise(r => setTimeout(r, ms))
const visible = (s: ShadowRoot) => [...s.querySelectorAll<HTMLElement>('[data-qa-item]')].filter(e => !e.classList.contains('ur-hide'))

async function mount(): Promise<ShadowRoot> {
  const el = document.createElement('univer-reviews')
  el.setAttribute('product-id', 'p1')
  el.setAttribute('workspace-id', '00000000-0000-0000-0000-000000000000')
  el.setAttribute('api-url', 'http://api.test')
  el.setAttribute('show-qa', 'true')
  document.body.appendChild(el)
  await tick()
  return el.shadowRoot!
}

describe('Perguntas & Respostas', () => {
  it('não busca perguntas até o painel ser aberto', async () => {
    calls.length = 0
    const s = await mount()
    expect(calls.some(c => c.includes('/public/questions/'))).toBe(false)
    s.querySelector<HTMLButtonElement>('[data-tab="qa"]')!.click()
    await tick()
    expect(calls.some(c => c.includes('/public/questions/'))).toBe(true)
  })

  it('mostra 5 por vez, selo só nas da loja e data só na do cliente', async () => {
    const s = await mount()
    s.querySelector<HTMLButtonElement>('[data-tab="qa"]')!.click()
    await tick()
    expect(s.querySelector('.ur-qa2-h h3')!.textContent).toBe('Perguntas & Respostas')
    expect(visible(s)).toHaveLength(5)
    const first = s.querySelector('[data-qa-item]')!
    expect(first.querySelector('.ur-qa-tag')).toBeNull()
    expect(first.querySelector('.ur-qa-dt')).not.toBeNull()
    expect(s.querySelectorAll('.ur-qa-tag').length).toBe(8)
    s.querySelector<HTMLButtonElement>('[data-action="qa-more"]')!.click()
    await tick()
    expect(visible(s)).toHaveLength(9)
  })

  it('busca filtra sem recarregar e avisa quando não acha', async () => {
    const s = await mount()
    s.querySelector<HTMLButtonElement>('[data-tab="qa"]')!.click()
    await tick()
    const inp = s.querySelector<HTMLInputElement>('[data-qa-search]')!
    inp.value = 'química'; inp.dispatchEvent(new Event('input'))
    expect(visible(s)).toHaveLength(1)
    inp.value = 'zzzz'; inp.dispatchEvent(new Event('input'))
    expect(s.querySelector<HTMLElement>('[data-qa-none]')!.hidden).toBe(false)
    inp.value = ''; inp.dispatchEvent(new Event('input'))
    expect(visible(s)).toHaveLength(5)
  })

  it('botão Perguntar abre o formulário com campo anti-robô', async () => {
    const s = await mount()
    s.querySelector<HTMLButtonElement>('[data-tab="qa"]')!.click()
    await tick()
    s.querySelector<HTMLButtonElement>('[data-action="open-question-form"]')!.click()
    await tick()
    expect(s.querySelector('.ur-form-title')!.textContent).toContain('O que você quer saber')
    expect(s.querySelector('input[name="website"]')).not.toBeNull()
  })
})
