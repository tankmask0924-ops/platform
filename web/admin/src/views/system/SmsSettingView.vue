<script setup lang="ts">
import { ElMessage, ElMessageBox } from 'element-plus'
import { computed, onMounted, reactive, ref } from 'vue'
import { type SmsSetting, smsSettingApi } from '@/api/system'
import { usePermissionStore } from '@/stores/permission'

/**
 * 短信配置（阿里云短信）。启用后：管理后台登录要短信验证码（管理员要先设置手机号），
 * 商户可以开登录短信验证，商户重置 AppSecret 要短信验证码，没绑定手机的商户要先绑定。找回密码也用这里的配置。
 */
const permission = usePermissionStore()
const canManage = computed(() => permission.can('setting.manage'))
const setting = ref<SmsSetting | null>(null)
const loading = ref(false)
const saving = ref(false)
const form = reactive({ enabled: false, access_key_id: '', access_key_secret: '', sign_name: '', code_template: '' })
const testMobile = ref('')

async function load() {
  loading.value = true
  try {
    setting.value = await smsSettingApi.get()
    Object.assign(form, {
      enabled: setting.value.enabled,
      access_key_id: setting.value.access_key_id,
      access_key_secret: '',
      sign_name: setting.value.sign_name,
      code_template: setting.value.code_template,
    })
  } finally {
    loading.value = false
  }
}

async function save() {
  if (form.enabled && !setting.value?.enabled) {
    try {
      await ElMessageBox.confirm(
        '启用后，所有管理员登录都要输入发到手机的验证码，没有设置手机号的管理员将登不上。请先确认自己的账号已设置手机号、并测试过能收到短信。',
        '启用短信验证',
        { type: 'warning' },
      )
    } catch {
      return
    }
  }
  saving.value = true
  try {
    setting.value = await smsSettingApi.update({ ...form })
    form.access_key_secret = ''
    ElMessage.success('已保存')
  } finally {
    saving.value = false
  }
}

async function test() {
  const result = await smsSettingApi.test(testMobile.value.trim())
  if (result.success) {
    ElMessage.success(result.message)
  } else {
    ElMessageBox.alert(result.message, '发送失败', { type: 'error' })
  }
}

onMounted(async () => {
  await permission.load()
  load()
})
</script>

<template>
  <el-card v-loading="loading" shadow="never" header="短信配置（阿里云短信）">
    <el-alert
      type="info"
      :closable="false"
      show-icon
      class="block"
      title="启用后：管理后台登录要短信验证码；商户后台可以自己开登录短信验证，重置 AppSecret 要短信验证码，没绑定手机的商户先要绑定。没启用时都只要密码。验证码模板的变量名必须是 code。"
    />
    <el-form label-width="140px" class="form" :disabled="!canManage" @submit.prevent="save">
      <el-form-item label="启用">
        <el-switch v-model="form.enabled" />
        <el-tag v-if="setting" :type="setting.available ? 'success' : 'info'" class="state">{{ setting.available ? '生效中' : '未生效' }}</el-tag>
      </el-form-item>
      <el-form-item label="AccessKey ID">
        <el-input v-model="form.access_key_id" />
      </el-form-item>
      <el-form-item label="AccessKey Secret">
        <el-input
          v-model="form.access_key_secret"
          type="password"
          show-password
          :placeholder="setting?.access_key_secret_set ? '已设置，留空不改' : '必填'"
          autocomplete="new-password"
        />
      </el-form-item>
      <el-form-item label="短信签名">
        <el-input v-model="form.sign_name" maxlength="32" />
      </el-form-item>
      <el-form-item label="验证码模板">
        <el-input v-model="form.code_template" placeholder="SMS_123456789" />
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit" :loading="saving">保存</el-button>
      </el-form-item>
      <el-form-item label="测试发送">
        <el-input v-model="testMobile" maxlength="11" placeholder="手机号" style="width: 180px" />
        <el-button class="state" @click="test">发一条测试验证码</el-button>
      </el-form-item>
    </el-form>
  </el-card>
</template>

<style scoped>
.block {
  margin-bottom: 16px;
}

.form {
  max-width: 620px;
}

.state {
  margin-left: 12px;
}
</style>
