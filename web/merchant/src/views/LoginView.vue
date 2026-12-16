<script setup lang="ts">
import { type LoginForm, LoginPanel } from '@platform/shared'
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { login, resendLoginCode, verifyLogin } from '@/api/auth'
import { useAccountStore } from '@/stores/account'
import { useAuthStore } from '@/stores/auth'
import { useSiteStore } from '@/stores/site'

const route = useRoute()
const router = useRouter()
const auth = useAuthStore()
const loading = ref(false)
const site = useSiteStore()
// 要短信验证码时的第二步
const sms = ref<{ ticket: string; mobile: string; codeSent: boolean } | null>(null)

async function onSubmit(form: LoginForm) {
  loading.value = true
  try {
    const result = await login(form)
    if (result.need_sms) {
      sms.value = { ticket: result.ticket, mobile: result.mobile, codeSent: result.code_sent }
      return
    }
    await finish(result.token, result.username)
  } finally {
    loading.value = false
  }
}

async function onVerify(code: string) {
  loading.value = true
  try {
    const result = await verifyLogin(sms.value!.ticket, code)
    await finish(result.token, result.username)
  } catch (e) {
    // 登录已过期（ticket 10 分钟有效）时回到第一步，拦截器已经弹过提示
    if ((e as { response?: { status?: number } }).response?.status === 401) {
      sms.value = null
    }
    throw e
  } finally {
    loading.value = false
  }
}

const resend = () => resendLoginCode(sms.value!.ticket)

async function finish(token: string, username: string) {
  auth.setSession(token, username)
  // 换了账号登录，资料（要不要先绑定手机）重新取
  useAccountStore().reset()
  const redirect = route.query.redirect
  await router.replace(typeof redirect === 'string' && redirect.startsWith('/') ? redirect : '/')
}
</script>

<template>
  <LoginPanel :title="site.name" :loading="loading" :sms="sms" :resend="resend" @submit="onSubmit" @verify="onVerify" @back="sms = null">
    <template #footer>
      还没有账号？<router-link :to="{ name: 'register' }">注册商户</router-link>
      <span class="sep">|</span>
      <router-link :to="{ name: 'forgot-password' }">忘记密码</router-link>
      <div class="hint">使用注册时填写的手机号或邮箱登录</div>
    </template>
  </LoginPanel>
</template>

<style scoped>
.sep {
  margin: 0 8px;
  color: #dcdfe6;
}

.hint {
  margin-top: 8px;
  color: #909399;
  font-size: 12px;
}
</style>
