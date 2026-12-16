<script setup lang="ts">
import { ImageUpload, StatusTag } from '@platform/shared'
import { ElMessage, ElMessageBox, type FormInstance } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { computed, onMounted, reactive, ref } from 'vue'
import {
  type AlipayAccount,
  alipayAccountApi,
  type AlipayAccountForm,
  type Merchant,
  merchantApi,
  type PaymentAccountForm,
  type ReceivingAccount,
  receivingAccountApi,
  uploadApi,
} from '@/api/admin'
import { supplierStatusLabels } from '@/labels'
import { usePermissionStore } from '@/stores/permission'

/**
 * 收款配置：线下打款的收款账户（支付宝 / 对公，分配给商户）和支付宝转账加款账户（开放平台应用 + 固定收款码）。
 * 按商户配置在商户列表的「收款配置」里。
 */
const permission = usePermissionStore()
const canEdit = computed(() => permission.can('funding.config'))
const tab = ref<'receiving' | 'alipay'>('receiving')

// ---- 收款账户 ----
const accounts = ref<ReceivingAccount[]>([])
const loading = ref(false)

async function load() {
  loading.value = true
  try {
    accounts.value = await receivingAccountApi.list()
  } finally {
    loading.value = false
  }
}

const dialogVisible = ref(false)
const editing = ref<ReceivingAccount | null>(null)
const saving = ref(false)
const form = reactive<PaymentAccountForm>({ type: 'bank', account_name: '', account_no: '', bank_name: '', remark: '' })

function openDialog(row?: ReceivingAccount) {
  editing.value = row ?? null
  Object.assign(
    form,
    row
      ? { type: row.type, account_name: row.account_name, account_no: row.account_no, bank_name: row.bank_name ?? '', remark: row.remark ?? '' }
      : { type: 'bank', account_name: '', account_no: '', bank_name: '', remark: '' },
  )
  dialogVisible.value = true
}

async function save() {
  saving.value = true
  try {
    if (editing.value) {
      await receivingAccountApi.update(editing.value.id, { ...form })
    } else {
      await receivingAccountApi.create({ ...form })
    }
    ElMessage.success('已保存')
    dialogVisible.value = false
    await load()
  } finally {
    saving.value = false
  }
}

async function toggle(row: ReceivingAccount) {
  const next = row.status === 'active' ? 'disabled' : 'active'
  if (next === 'disabled') {
    try {
      await ElMessageBox.confirm('停用后商户不能再选这个账户提交充值申请，已提交的申请不受影响。', '停用收款账户', { type: 'warning' })
    } catch {
      return
    }
  }
  await receivingAccountApi.setStatus(row.id, next)
  await load()
}

// 分配商户
const assignVisible = ref(false)
const assignTarget = ref<ReceivingAccount | null>(null)
const assignIds = ref<number[]>([])
const merchantOptions = ref<Merchant[]>([])
const merchantSearching = ref(false)

async function searchMerchants(keyword: string) {
  merchantSearching.value = true
  try {
    merchantOptions.value = (await merchantApi.list({ keyword, status: 'active', per_page: 50 })).data
  } finally {
    merchantSearching.value = false
  }
}

async function openAssign(row: ReceivingAccount) {
  assignTarget.value = row
  assignIds.value = [...row.merchant_ids]
  await searchMerchants('')
  assignVisible.value = true
}

const merchantLabel = (m: Merchant) => `#${m.id} ${m.name ?? ''} ${m.phone ?? m.email ?? ''}`.trim()
const assignedLabel = (id: number) => {
  const m = merchantOptions.value.find((o) => o.id === id)
  if (m) {
    return merchantLabel(m)
  }
  const i = assignTarget.value?.merchant_ids.indexOf(id) ?? -1
  return i >= 0 ? assignTarget.value!.merchant_labels[i] : `#${id}`
}

async function saveAssign() {
  await receivingAccountApi.assignMerchants(assignTarget.value!.id, assignIds.value)
  ElMessage.success('已保存')
  assignVisible.value = false
  await load()
}

// ---- 支付宝转账账户 ----
const alipayAccounts = ref<AlipayAccount[]>([])
const alipayLoading = ref(false)

async function loadAlipay() {
  alipayLoading.value = true
  try {
    alipayAccounts.value = await alipayAccountApi.list()
  } finally {
    alipayLoading.value = false
  }
}

const alipayVisible = ref(false)
const alipayEditing = ref<AlipayAccount | null>(null)
const alipaySaving = ref(false)
const alipayFormRef = ref<FormInstance>()
const emptyAlipay = (): AlipayAccountForm => ({
  name: '',
  app_id: '',
  private_key: '',
  alipay_public_key: '',
  account: '',
  account_name: '',
  qr_code: null,
  min_amount: '1.00',
  max_amount: '50000.00',
  remark: '',
})
const alipayForm = reactive<AlipayAccountForm>(emptyAlipay())

function openAlipay(row?: AlipayAccount) {
  alipayEditing.value = row ?? null
  Object.assign(
    alipayForm,
    row
      ? {
          name: row.name,
          app_id: row.app_id,
          private_key: '',
          alipay_public_key: row.alipay_public_key,
          account: row.account,
          account_name: row.account_name,
          qr_code: row.qr_code,
          min_amount: row.min_amount,
          max_amount: row.max_amount,
          remark: row.remark ?? '',
        }
      : emptyAlipay(),
  )
  alipayVisible.value = true
}

async function saveAlipay() {
  alipaySaving.value = true
  try {
    if (alipayEditing.value) {
      await alipayAccountApi.update(alipayEditing.value.id, { ...alipayForm })
    } else {
      await alipayAccountApi.create({ ...alipayForm })
    }
    ElMessage.success('已保存')
    alipayVisible.value = false
    await loadAlipay()
  } finally {
    alipaySaving.value = false
  }
}

async function toggleAlipay(row: AlipayAccount) {
  await alipayAccountApi.setStatus(row.id, row.status === 'active' ? 'disabled' : 'active')
  await loadAlipay()
}

async function testAlipay(row: AlipayAccount) {
  const result = await alipayAccountApi.test(row.id)
  if (result.success) {
    ElMessage.success(result.message)
  } else {
    ElMessageBox.alert(result.message, '测试失败', { type: 'error' })
  }
}

onMounted(async () => {
  await permission.load()
  load()
  loadAlipay()
})
</script>

<template>
  <el-card shadow="never">
    <el-tabs v-model="tab">
      <el-tab-pane label="线下打款收款账户" name="receiving">
        <el-alert
          type="info"
          :closable="false"
          show-icon
          title="商户打款到这些账户后提交充值申请。只有分配给商户、并且启用的账户，商户才能看到和选。也可以在商户列表里按商户勾选。不提供删除，不用了就停用。"
          class="block"
        />
        <div v-if="canEdit" class="toolbar">
          <el-button type="primary" :icon="Plus" @click="openDialog()">新增收款账户</el-button>
        </div>
        <el-table v-loading="loading" :data="accounts" border>
          <el-table-column prop="type_label" label="类型" width="90" />
          <el-table-column prop="account_name" label="户名 / 实名" min-width="140" />
          <el-table-column prop="account_no" label="账号" min-width="180" />
          <el-table-column label="开户行" min-width="150">
            <template #default="{ row }">{{ row.bank_name ?? '-' }}</template>
          </el-table-column>
          <el-table-column label="已分配商户" min-width="200">
            <template #default="{ row }">
              <span v-if="row.merchant_labels.length === 0" class="muted">未分配</span>
              <el-tag v-for="l in row.merchant_labels" :key="l" size="small" class="tag">{{ l }}</el-tag>
            </template>
          </el-table-column>
          <el-table-column label="备注" min-width="120">
            <template #default="{ row }">{{ row.remark ?? '-' }}</template>
          </el-table-column>
          <el-table-column label="状态" width="80">
            <template #default="{ row }"><StatusTag :map="supplierStatusLabels" :value="row.status" /></template>
          </el-table-column>
          <el-table-column v-if="canEdit" label="操作" width="180" fixed="right">
            <template #default="{ row }">
              <el-button link type="primary" @click="openDialog(row as ReceivingAccount)">编辑</el-button>
              <el-button link type="primary" @click="openAssign(row as ReceivingAccount)">分配商户</el-button>
              <el-button link :type="row.status === 'active' ? 'danger' : 'success'" @click="toggle(row as ReceivingAccount)">
                {{ row.status === 'active' ? '停用' : '启用' }}
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </el-tab-pane>

      <el-tab-pane label="支付宝转账加款账户" name="alipay">
        <el-alert
          type="info"
          :closable="false"
          show-icon
          class="block"
          title="商户扫固定收款码转账后提交支付宝订单号，平台按订单号查账务明细，对上了立即入账。应用要建在收款账号所在的企业支付宝下，开通账务明细查询权限，加签方式用公钥模式（RSA2）。每个商户在商户列表「收款配置」里指定用哪个账户。"
        />
        <div v-if="canEdit" class="toolbar">
          <el-button type="primary" :icon="Plus" @click="openAlipay()">新增支付宝账户</el-button>
        </div>
        <el-table v-loading="alipayLoading" :data="alipayAccounts" border>
          <el-table-column prop="name" label="名称" min-width="130" />
          <el-table-column prop="app_id" label="AppID" width="170" />
          <el-table-column label="收款账号" min-width="180">
            <template #default="{ row }">{{ row.account }}（{{ row.account_name }}）</template>
          </el-table-column>
          <el-table-column label="收款码" width="80">
            <template #default="{ row }">
              <el-image v-if="row.qr_code" :src="row.qr_code" :preview-src-list="[row.qr_code]" preview-teleported fit="cover" class="qr" />
            </template>
          </el-table-column>
          <el-table-column label="单笔限额" width="160">
            <template #default="{ row }">{{ row.min_amount }} ~ {{ row.max_amount }}</template>
          </el-table-column>
          <el-table-column label="状态" width="80">
            <template #default="{ row }"><StatusTag :map="supplierStatusLabels" :value="row.status" /></template>
          </el-table-column>
          <el-table-column v-if="canEdit" label="操作" width="180" fixed="right">
            <template #default="{ row }">
              <el-button link type="primary" @click="openAlipay(row as AlipayAccount)">编辑</el-button>
              <el-button link type="primary" @click="testAlipay(row as AlipayAccount)">测试连接</el-button>
              <el-button link :type="row.status === 'active' ? 'danger' : 'success'" @click="toggleAlipay(row as AlipayAccount)">
                {{ row.status === 'active' ? '停用' : '启用' }}
              </el-button>
            </template>
          </el-table-column>
        </el-table>
      </el-tab-pane>
    </el-tabs>
  </el-card>

  <el-dialog v-model="dialogVisible" :title="editing ? '编辑收款账户' : '新增收款账户'" width="480px">
    <el-form label-width="100px" @submit.prevent="save">
      <el-form-item label="类型">
        <el-radio-group v-model="form.type">
          <el-radio value="bank">对公账户</el-radio>
          <el-radio value="alipay">支付宝</el-radio>
        </el-radio-group>
      </el-form-item>
      <el-form-item :label="form.type === 'bank' ? '户名' : '支付宝实名'">
        <el-input v-model="form.account_name" maxlength="64" />
      </el-form-item>
      <el-form-item :label="form.type === 'bank' ? '对公账号' : '支付宝账号'">
        <el-input v-model="form.account_no" maxlength="64" />
      </el-form-item>
      <el-form-item v-if="form.type === 'bank'" label="开户行">
        <el-input v-model="form.bank_name" maxlength="64" placeholder="写到支行" />
      </el-form-item>
      <el-form-item label="备注">
        <el-input v-model="form.remark" maxlength="255" placeholder="商户能看到，如：转账请备注商户编号" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="save">保存</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="assignVisible" title="分配商户" width="560px">
    <p class="muted">选中的商户提交充值申请时能选这个账户（整体替换）。</p>
    <el-select
      v-model="assignIds"
      multiple
      filterable
      remote
      :remote-method="searchMerchants"
      :loading="merchantSearching"
      placeholder="搜索 ID / 手机号 / 公司名称"
      style="width: 100%"
    >
      <el-option v-for="m in merchantOptions" :key="m.id" :label="merchantLabel(m)" :value="m.id" />
      <!-- 已分配但不在当前搜索结果里的，也要显示出来 -->
      <el-option
        v-for="id in assignIds.filter((i) => !merchantOptions.some((m) => m.id === i))"
        :key="`a${id}`"
        :label="assignedLabel(id)"
        :value="id"
      />
    </el-select>
    <template #footer>
      <el-button @click="assignVisible = false">取消</el-button>
      <el-button type="primary" @click="saveAssign">保存</el-button>
    </template>
  </el-dialog>

  <el-dialog v-model="alipayVisible" :title="alipayEditing ? '编辑支付宝账户' : '新增支付宝账户'" width="640px" :close-on-click-modal="false">
    <el-form ref="alipayFormRef" label-width="120px">
      <el-form-item label="名称">
        <el-input v-model="alipayForm.name" maxlength="64" placeholder="后台区分用" />
      </el-form-item>
      <el-form-item label="AppID">
        <el-input v-model="alipayForm.app_id" maxlength="16" />
      </el-form-item>
      <el-form-item label="应用私钥">
        <el-input
          v-model="alipayForm.private_key"
          type="textarea"
          :rows="3"
          :placeholder="alipayEditing ? '已设置，留空不改' : '支付宝密钥工具生成的应用私钥'"
        />
      </el-form-item>
      <el-form-item label="支付宝公钥">
        <el-input v-model="alipayForm.alipay_public_key" type="textarea" :rows="3" placeholder="开放平台「接口加签方式」里的支付宝公钥（不是应用公钥）" />
      </el-form-item>
      <el-form-item label="收款支付宝账号">
        <el-input v-model="alipayForm.account" maxlength="64" placeholder="手机号或邮箱" />
      </el-form-item>
      <el-form-item label="收款人姓名">
        <el-input v-model="alipayForm.account_name" maxlength="64" />
      </el-form-item>
      <el-form-item label="收款码">
        <ImageUpload v-model="alipayForm.qr_code" :upload="uploadApi.image" />
      </el-form-item>
      <el-form-item label="单笔金额">
        <el-input v-model="alipayForm.min_amount" style="width: 140px" />
        <span class="range">~</span>
        <el-input v-model="alipayForm.max_amount" style="width: 140px" />
      </el-form-item>
      <el-form-item label="备注">
        <el-input v-model="alipayForm.remark" maxlength="255" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="alipayVisible = false">取消</el-button>
      <el-button type="primary" :loading="alipaySaving" @click="saveAlipay">保存</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.block,
.toolbar {
  margin-bottom: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.tag {
  margin: 2px 4px 2px 0;
}

.qr {
  width: 40px;
  height: 40px;
}

.range {
  margin: 0 8px;
}
</style>
