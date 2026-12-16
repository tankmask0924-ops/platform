import { defineStore } from 'pinia'
import { ref } from 'vue'
import type { Me } from '@/api/auth'

/**
 * 当前商户的资料缓存，路由守卫用它判断要不要先去绑定手机（平台启用了短信、还没绑定手机时）。
 */
export const useAccountStore = defineStore('merchant-account', () => {
  const me = ref<Me | null>(null)

  function set(value: Me) {
    me.value = value
  }

  function reset() {
    me.value = null
  }

  return { me, set, reset }
})
