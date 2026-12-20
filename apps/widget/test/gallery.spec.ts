import { describe, it, expect, beforeAll, beforeEach, afterEach, vi } from 'vitest'

// Miniaturas e galeria em tela cheia das fotos e vídeos de clientes.

beforeAll(async () => {
  await import('../src/widget')
})

afterEach(() => {
  document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }))
  vi.unstubAllGlobals()
  document.body.innerHTML = ''
})

const photo = (n: number) => ({ type: 'image', url: `https://cdn/${n}.jpg`, thumb_url: `https://cdn/${n}_t.jpg` })
const base = {
  rating: 4, title: 'Cronograma', body: 'Adorei <b>mesmo</b>', author_country: null, author_avatar_url: null,
  is_verified_purchase: true, is_featured: false, helpful_count: 0, unhelpful_count: 0, language: 'pt-BR',
  created_at: '2026-08-10T12:00:00Z', replies: [{ body: 'Obrigada!', author_name: 'Loja' }], is_synthetic: false,
}
const reviews = [
  { ...base, id: 'a', author_name: 'Isabela', media: [
    { type: 'video', url: 'https://cdn/v.mp4', thumb_url: 'https://cdn/v.jpg', duration_sec: 72 },
    photo(1), photo(2), photo(3), photo(4), photo(5)] },
  { ...base, id: 'b', author_name: 'Bia', media: [{ type: 'video', url: 'https://cdn/novo.mov', thumb_url: null }] },
]

let root: ShadowRoot
const gallery = () => [...document.body.children].map(c => c.shadowRoot?.querySelector('[role="dialog"]')).find(Boolean) as HTMLElement | undefined
const key = (k: string) => document.dispatchEvent(new KeyboardEvent('keydown', { key: k, cancelable: true }))
const tile = (n: number) => root.querySelectorAll<HTMLButtonElement>('.ur-sc-card .ur-tile')[n]

beforeEach(async () => {
  vi.stubGlobal('fetch', vi.fn(async (input: string) => {
    const path = new URL(String(input)).pathname
    const data = path.includes('/summary/') ? { product_id: 'p', total_reviews: 2, avg_rating: 4, media_count: 2, rating_distribution: [] }
      : path.includes('/reviews/') ? reviews : {}
    return { ok: true, json: async () => ({ data, meta: { total_pages: 1, total_count: 2 } }) }
  }))
  const el = document.createElement('univer-reviews')
  for (const [k, v] of Object.entries({ 'product-id': 'p', 'api-url': 'http://api.test', layout: 'showcase', 'show-qa': 'false' })) el.setAttribute(k, v)
  document.body.appendChild(el)
  for (let i = 0; i < 5; i++) await new Promise(r => setTimeout(r, 0))
  root = el.shadowRoot!
})

describe('miniaturas', () => {
  it('vídeo mostra capa, play e duração; com mais de 4, a última diz quantas faltam', () => {
    const first = tile(0)
    expect(first.querySelector('img')?.getAttribute('src')).toBe('https://cdn/v.jpg')
    expect(first.querySelector('.ur-tile-play')).not.toBeNull()
    expect(first.querySelector('.ur-tile-time')?.textContent).toBe('1:12')
    expect(first.getAttribute('aria-label')).toBe('Vídeo 1 de 6 · Isabela')
    expect(root.querySelectorAll('.ur-sc-card')[0].querySelectorAll('.ur-tile')).toHaveLength(4)
    expect(tile(3).querySelector('.ur-tile-more')?.textContent).toBe('+2')
  })

  it('vídeo ainda sem capa usa um quadro do próprio arquivo', () => {
    expect(tile(4).querySelector('video')?.getAttribute('src')).toBe('https://cdn/novo.mov#t=0.5')
  })

  it('arquivo que não abre some, e a faixa vazia some junto', () => {
    tile(4).querySelector('video')!.dispatchEvent(new Event('error'))
    expect(root.querySelectorAll('.ur-sc-card')[1].querySelector('.ur-media-row')).toBeNull()
  })
})

describe('galeria', () => {
  it('abre no item clicado com a avaliação ao lado, sem interpretar HTML do texto', () => {
    tile(1).click()
    const g = gallery()!
    expect(g.querySelector('.stage img')?.getAttribute('src')).toBe('https://cdn/1.jpg')
    expect(g.querySelector('.n')?.textContent).toBe('2 / 6')
    const info = g.querySelector('.info')!
    expect(info.textContent).toContain('Isabela')
    expect(info.textContent).toContain('10/08/2026')
    expect(info.textContent).toContain('Adorei <b>mesmo</b>')
    expect(info.textContent).toContain('Obrigada!')
    expect(info.querySelector('.ok')).not.toBeNull()
    expect(info.querySelector('.ai')).toBeNull()
  })

  it('setas do teclado navegam em volta, Esc fecha, devolve o foco e a rolagem', () => {
    const opener = tile(0)
    opener.click()
    expect(document.documentElement.style.overflow).toBe('hidden')
    key('ArrowLeft')
    expect(gallery()!.querySelector('.n')?.textContent).toBe('6 / 6')
    key('ArrowRight')
    expect(gallery()!.querySelector('.stage video')?.getAttribute('src')).toBe('https://cdn/v.mp4')
    key('Escape')
    expect(gallery()).toBeUndefined()
    expect(document.documentElement.style.overflow).toBe('')
    expect(root.activeElement).toBe(opener)
  })

  it('na faixa de clientes passa de uma avaliação para outra; "+2" mostra todas', () => {
    root.querySelectorAll<HTMLButtonElement>('.ur-sc-thumbs .ur-tile')[6].click()
    expect(gallery()!.querySelector('.who')?.textContent).toBe('Bia')
    key('ArrowLeft')
    expect(gallery()!.querySelector('.who')?.textContent).toBe('Isabela')
  })

  it('avisa quando o arquivo não abre', () => {
    tile(1).click()
    gallery()!.querySelector('.stage img')!.dispatchEvent(new Event('error'))
    expect(gallery()!.querySelector('.err')?.textContent).toContain('Não foi possível')
  })
})
