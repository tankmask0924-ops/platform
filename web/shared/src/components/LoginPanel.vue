<script setup lang="ts">
import { Lock, User } from '@element-plus/icons-vue'
import type { FormInstance, FormRules } from 'element-plus'
import { reactive, ref } from 'vue'
import type { LoginForm } from '../types'
import SmsCodeInput from './SmsCodeInput.vue'

defineProps<{
  title: string
  loading?: boolean
  /** 账号密码对了、要输短信验证码时传入（打码后的手机号、这次是不是刚发过） */
  sms?: { mobile: string; codeSent: boolean } | null
  /** 重新发送验证码 */
  resend?: () => Promise<unknown>
}>()

const emit = defineEmits<{
  submit: [form: LoginForm]
  verify: [code: string]
  back: []
}>()

const code = ref('')

function onVerify() {
  if (/^\d{6}$/.test(code.value.trim())) {
    emit('verify', code.value.trim())
  }
}

const formRef = ref<FormInstance>()
const form = reactive<LoginForm>({ username: '', password: '' })
const rules: FormRules<LoginForm> = {
  username: [{ required: true, message: '请输入账号', trigger: 'blur' }],
  password: [{ required: true, message: '请输入密码', trigger: 'blur' }],
}

async function onSubmit() {
  const valid = await formRef.value?.validate().catch(() => false)
  if (valid) {
    emit('submit', { ...form })
  }
}
</script>

<template>
  <div class="login">
    <el-card class="card" shadow="always">
      <h1 class="title">{{ title }}</h1>
      <el-form v-if="sms" size="large" @submit.prevent="onVerify">
        <p class="sms-hint">
          验证码{{ sms.codeSent ? '已发送' : '刚发过，仍然有效' }}到 {{ sms.mobile }}，5 分钟内有效
        </p>
        <el-form-item>
          <SmsCodeInput v-model="code" size="large" :send="resend ?? (async () => undefined)" :already-sent="true" />
        </el-form-item>
        <el-button type="primary" size="large" class="submit" native-type="submit" :loading="loading" :disabled="!/^\d{6}$/.test(code.trim())">
          验证并登录
        </el-button>
        <el-button link class="back" @click="code = ''; emit('back')">返回重新输入账号密码</el-button>
      </el-form>
      <el-form v-else ref="formRef" :model="form" :rules="rules" size="large" @submit.prevent="onSubmit">
        <el-form-item prop="username">
          <el-input v-model="form.username" placeholder="账号" :prefix-icon="User" />
        </el-form-item>
        <el-form-item prop="password">
          <el-input v-model="form.password" type="password" placeholder="密码" :prefix-icon="Lock" show-password />
        </el-form-item>
        <el-button type="primary" size="large" class="submit" native-type="submit" :loading="loading">登录</el-button>
      </el-form>
      <div v-if="$slots.footer && !sms" class="footer">
        <slot name="footer" />
      </div>
    </el-card>
  </div>
</template>

<style scoped>
.login {
  display: flex;
  align-items: center;
  justify-content: center;
  height: 100%;
  background: linear-gradient(135deg, #001529 0%, #0c3a6b 100%);
}

.card {
  width: 380px;
  padding: 12px 8px;
}

.title {
  margin: 0 0 28px;
  text-align: center;
  font-size: 24px;
  font-weight: 600;
}

.submit {
  width: 100%;
}

.sms-hint {
  margin: 0 0 16px;
  color: #606266;
  font-size: 14px;
}

.back {
  display: block;
  margin: 12px auto 0;
}

.footer {
  margin-top: 16px;
  text-align: center;
  font-size: 14px;
}
</style>
