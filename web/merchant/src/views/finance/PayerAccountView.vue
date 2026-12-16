<script setup lang="ts">
import { payerAccountStatusLabels, StatusTag } from '@platform/shared'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { onMounted, reactive, ref } from 'vue'
import { type PayerAccount, payerAccountApi, type PaymentAccountForm } from '@/api/merchant'

const rows = ref<PayerAccount[]>([])
const loading = ref(false)

async function load() {
  loading.value = true
  try {
    rows.value = await payerAccountApi.list()
  } finally {
    loading.value = false
  }
}

const dialogVisible = ref(false)
const editing = ref<PayerAccount | null>(null)
const saving = ref(false)
const formRef = ref<FormInstance>()
const form = reactive<PaymentAccountForm>({ type: 'bank', account_name: '', account_no: '', bank_name: '' })
const rules: FormRules = {
  account_name: [{ required: true, message: '请输入户名 / 支付宝实名', trigger: 'blur' }],
  account_no: [{ required: true, message: '请输入账号', trigger: 'blur' }],
  bank_name: [
    {
      validator: (_rule, value: string, callback) =>
        callback(form.type === 'bank' && value.trim() === '' ? new Error('请输入开户行，写到支行') : undefined),
      trigger: 'blur',
    },
  ],
}

function openDialog(row?: PayerAccount) {
  editing.value = row ?? null
  Object.assign(form, row
    ? { type: row.type, account_name: row.account_name, account_no: row.account_no, bank_name: row.bank_name ?? '' }
    : { type: 'bank', account_name: '', account_no: '', bank_name: '' })
  dialogVisible.value = true
}

async function save() {
  if (!(await formRef.value?.validate().catch(() => false))) {
    return
  }
  saving.value = true
  try {
    if (editing.value) {
      await payerAccountApi.update(editing.value.id, { ...form })
    } else {
      await payerAccountApi.create({ ...form })
    }
    ElMessage.success('已提交，平台审核通过后才能使用')
    dialogVisible.value = false
    await load()
  } finally {
    saving.value = false
  }
}

async function remove(row: PayerAccount) {
  try {
    await ElMessageBox.confirm(`删除付款账号「${row.account_name} ${row.account_no}」？已提交的充值申请不受影响。`, '删除', { type: 'warning' })
  } catch {
    return
  }
  await payerAccountApi.remove(row.id)
  ElMessage.success('已删除')
  await load()
}

onMounted(load)
</script>

<template>
  <el-card shadow="never">
    <el-alert
      type="info"
      :closable="false"
      show-icon
      title="付款账号是你给平台打款用的账号，只支持支付宝和对公账户。新增、修改后要等平台审核通过，才能在充值申请里选用。最多 20 个。"
      class="block"
    />
    <div class="toolbar">
      <el-button type="primary" :icon="Plus" @click="openDialog()">添加付款账号</el-button>
    </div>
    <el-table v-loading="loading" :data="rows" border>
      <el-table-column prop="type_label" label="类型" width="100" />
      <el-table-column prop="account_name" label="户名 / 实名" min-width="140" />
      <el-table-column prop="account_no" label="账号" min-width="180" />
      <el-table-column label="开户行" min-width="160">
        <template #default="{ row }">{{ row.bank_name ?? '-' }}</template>
      </el-table-column>
      <el-table-column label="状态" width="90">
        <template #default="{ row }"><StatusTag :map="payerAccountStatusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column label="驳回原因" min-width="160">
        <template #default="{ row }">{{ row.reject_reason ?? '-' }}</template>
      </el-table-column>
      <el-table-column prop="updated_at" label="提交时间" width="170" />
      <el-table-column label="操作" width="120" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="openDialog(row as PayerAccount)">修改</el-button>
          <el-button link type="danger" @click="remove(row as PayerAccount)">删除</el-button>
        </template>
      </el-table-column>
    </el-table>
  </el-card>

  <el-dialog v-model="dialogVisible" :title="editing ? '修改付款账号' : '添加付款账号'" width="480px" @closed="formRef?.clearValidate()">
    <el-alert v-if="editing" type="warning" :closable="false" show-icon title="修改后要重新审核，审核通过前不能用" class="block" />
    <el-form ref="formRef" :model="form" :rules="rules" label-width="100px">
      <el-form-item label="类型">
        <el-radio-group v-model="form.type">
          <el-radio value="bank">对公账户</el-radio>
          <el-radio value="alipay">支付宝</el-radio>
        </el-radio-group>
      </el-form-item>
      <el-form-item :label="form.type === 'bank' ? '户名' : '支付宝实名'" prop="account_name">
        <el-input v-model="form.account_name" maxlength="64" />
      </el-form-item>
      <el-form-item :label="form.type === 'bank' ? '对公账号' : '支付宝账号'" prop="account_no">
        <el-input v-model="form.account_no" maxlength="64" :placeholder="form.type === 'bank' ? '6~32 位数字' : '手机号或邮箱'" />
      </el-form-item>
      <el-form-item v-if="form.type === 'bank'" label="开户行" prop="bank_name">
        <el-input v-model="form.bank_name" maxlength="64" placeholder="写到支行" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">提交审核</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.block,
.toolbar {
  margin-bottom: 16px;
}
</style>
