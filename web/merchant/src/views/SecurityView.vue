<script setup lang="ts">
import { SmsCodeInput } from '@platform/shared'
import { ElMessage } from 'element-plus'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import { bindMobile, fetchMe, type Me, sendBindCode, setSmsLogin } from '@/api/auth'
import { useAuthStore } from '@/stores/auth'
import { useAccountStore } from '@/stores/account'

const router = useRouter()
const auth = useAuthStore()
const account = useAccountStore()
const me = ref<Me | null>(null)
const loading = ref(false)

async function load() {
  loading.value = true
  try {
    me.value = await fetchMe()
    account.set(me.value)
  } finally {
    loading.value = false
  }
}

const maskedPhone = computed(() => {
  const phone = me.value?.phone
  return phone && phone.length === 11 ? `${phone.slice(0, 3)}****${phone.slice(-4)}` : phone
})

// ---- 绑定 / 修改手机 ----
const bindForm = reactive({ mobile: '', code: '', password: '' })
const binding = ref(false)

function sendCode() {
  if (!/^1\d{10}$/.test(bindForm.mobile.trim())) {
    ElMessage.error('请输入 11 位手机号')
    return Promise.reject(new Error('invalid mobile'))
  }
  return sendBindCode(bindForm.mobile.trim())
}

async function bind() {
  if (!/^1\d{10}$/.test(bindForm.mobile.trim()) || !/^\d{6}$/.test(bindForm.code.trim()) || bindForm.password === '') {
    ElMessage.error('请填写手机号、6 位验证码和登录密码')
    return
  }
  binding.value = true
  try {
    const wasForced = me.value?.must_bind_mobile
    const result = await bindMobile({ mobile: bindForm.mobile.trim(), code: bindForm.code.trim(), password: bindForm.password })
    ElMessage.success('已绑定，以后可以用这个手机号登录')
    if (auth.username === me.value?.phone) {
      auth.setSession(auth.token!, result.phone)
    }
    Object.assign(bindForm, { mobile: '', code: '', password: '' })
    await load()
    if (wasForced) {
      await router.replace('/')
    }
  } finally {
    binding.value = false
  }
}

// ---- 登录短信验证 ----
const smsPassword = ref('')
const toggling = ref(false)

async function toggleSmsLogin(enabled: boolean) {
  if (smsPassword.value === '') {
    ElMessage.error('请先输入登录密码')
    return
  }
  toggling.value = true
  try {
    await setSmsLogin(enabled, smsPassword.value)
    smsPassword.value = ''
    ElMessage.success(enabled ? '已开启，以后登录要输入短信验证码' : '已关闭')
    await load()
  } finally {
    toggling.value = false
  }
}

onMounted(load)
</script>

<template>
  <div v-loading="loading" class="page">
    <el-alert
      v-if="me?.must_bind_mobile"
      type="warning"
      show-icon
      :closable="false"
      title="请先绑定手机号：平台已开启短信验证，重置密钥、登录验证码都发到这个手机，绑定前其他功能暂时不能使用。"
    />

    <el-card shadow="never" header="绑定手机">
      <p class="muted">
        当前手机：{{ maskedPhone ?? '未绑定' }}。手机号也是登录账号和找回密码用的号码，修改后用新号码登录。
      </p>
      <el-form v-if="me?.sms_available" label-width="100px" class="form" @submit.prevent="bind">
        <el-form-item :label="me.phone ? '新手机号' : '手机号'">
          <el-input v-model="bindForm.mobile" maxlength="11" />
        </el-form-item>
        <el-form-item label="验证码">
          <SmsCodeInput v-model="bindForm.code" :send="sendCode" />
        </el-form-item>
        <el-form-item label="登录密码">
          <el-input v-model="bindForm.password" type="password" show-password autocomplete="current-password" />
        </el-form-item>
        <el-form-item>
          <el-button type="primary" native-type="submit" :loading="binding">{{ me.phone ? '修改手机' : '绑定手机' }}</el-button>
        </el-form-item>
      </el-form>
      <p v-else class="muted">平台还没有开通短信服务，暂时不能绑定或修改手机。</p>
    </el-card>

    <el-card v-if="!me?.must_bind_mobile" shadow="never" header="登录短信验证">
      <p class="muted">
        开启后，登录时输对密码还要输入发到绑定手机的验证码。当前：
        <el-tag :type="me?.sms_login_enabled ? 'success' : 'info'" size="small">{{ me?.sms_login_enabled ? '已开启' : '未开启' }}</el-tag>
      </p>
      <el-form label-width="100px" class="form" @submit.prevent>
        <el-form-item label="登录密码">
          <el-input v-model="smsPassword" type="password" show-password autocomplete="current-password" />
        </el-form-item>
        <el-form-item>
          <el-button
            v-if="!me?.sms_login_enabled"
            type="primary"
            :disabled="!me?.sms_available || !me?.phone"
            :loading="toggling"
            @click="toggleSmsLogin(true)"
          >
            开启
          </el-button>
          <el-button v-else type="danger" plain :loading="toggling" @click="toggleSmsLogin(false)">关闭</el-button>
          <span v-if="!me?.sms_available" class="muted hint">平台还没有开通短信服务</span>
          <span v-else-if="!me?.phone" class="muted hint">请先绑定手机</span>
        </el-form-item>
      </el-form>
    </el-card>
  </div>
</template>

<style scoped>
.page {
  display: flex;
  flex-direction: column;
  gap: 16px;
}

.form {
  max-width: 460px;
}

.muted {
  color: #909399;
  font-size: 14px;
}

.hint {
  margin-left: 12px;
}
</style>
