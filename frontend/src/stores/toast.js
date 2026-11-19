import { defineStore } from 'pinia'

export const useToast = defineStore('toast', {
  state: () => ({ items: [], seq: 0 }),
  actions: {
    push(text, kind = 'ok') {
      const id = ++this.seq
      this.items.push({ id, text, kind })
      setTimeout(() => (this.items = this.items.filter((i) => i.id !== id)), 4500)
    },
    ok(t) { this.push(t, 'ok') },
    error(t) { this.push(t, 'bad') },
  },
})
