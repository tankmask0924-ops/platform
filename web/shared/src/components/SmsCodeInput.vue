<script setup lang="ts">
import { onBeforeUnmount, ref } from 'vue'

/**
 * 短信验证码输入框 + 「获取验证码」按钮（60 秒倒计时）。send 由调用方提供，失败时不进入倒计时。
 */
const props = withDefaults(
  defineProps<{
    send: () => Promise<unknown>
    /** 打开时已经发过一次（登录第二步），直接开始倒计时 */
    alreadySent?: boolean
    size?: 'default' | 'large'
    disabled?: boolean
  }>(),
  { alreadySent: false, size: 'default', disabled: false },
)
const code = defineModel<string>({ required: true })

const countdown = ref(0)
const sending = ref(false)
let timer: ReturnType<typeof setInterval> | undefined

function startCountdown() {
  countdown.value = 60
  clearInterval(timer)
  timer = setInterval(() => {
    countdown.value -= 1
    if (countdown.value <= 0) {
      clearInterval(timer)
    }
  }, 1000)
}

async function onSend() {
  sending.value = true
  try {
    await props.send()
    startCountdown()
  } finally {
    sending.value = false
  }
}

if (props.alreadySent) {
  startCountdown()
}

onBeforeUnmount(() => clearInterval(timer))
</script>

<template>
  <el-input v-model="code" placeholder="6 位验证码" maxlength="6" :size="size" autocomplete="one-time-code">
    <template #append>
      <el-button :disabled="disabled || countdown > 0" :loading="sending" @click="onSend">
        {{ countdown > 0 ? `${countdown} 秒后重发` : '获取验证码' }}
      </el-button>
    </template>
  </el-input>
</template>
