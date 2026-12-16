<script setup lang="ts">
import { copyText, ImageUpload, money, onlinePaymentStatusLabels, rechargeRequestStatusLabels, StatusTag, usePagedList } from '@platform/shared'
import { ElMessage, ElMessageBox, type FormInstance, type FormRules } from 'element-plus'
import { Plus } from '@element-plus/icons-vue'
import { computed, onMounted, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import {
  type OnlinePayment,
  onlinePaymentApi,
  type OnlinePaymentOptions,
  type PayerAccount,
  payerAccountApi,
  type PaymentAccount,
  type ReceivingAccount,
  type RechargeRequest,
  rechargeApi,
  uploadApi,
} from '@/api/merchant'

const router = useRouter()
const tab = ref<'offline' | 'alipay'>('offline')

// ---- 线下打款：提交充值申请 ----
const list = usePagedList<RechargeRequest, object>(rechargeApi.list, {})
const { rows, total, page, perPage, loading } = list

const receivingAccounts = ref<ReceivingAccount[]>([])
const payerAccounts = ref<PayerAccount[]>([])
const approvedPayers = computed(() => payerAccounts.value.filter((a) => a.status === 'approved'))

const dialogVisible = ref(false)
const saving = ref(false)
const formRef = ref<FormInstance>()
const form = reactive({
  amount: '',
  proof_image: null as string | null,
  transfer_no: '',
  receiving_account_id: null as number | null,
  payer_account_id: null as number | null,
  paid_at: '',
  remark: '',
})
const rules: FormRules = {
  amount: [
    { required: true, message: '请输入充值金额', trigger: 'blur' },
    { pattern: /^\d+(\.\d{1,2})?$/, message: '金额格式不正确，最多两位小数', trigger: 'blur' },
    {
      validator: (_rule, value: string, callback) => callback(Number(value) > 0 ? undefined : new Error('金额必须大于 0')),
      trigger: 'blur',
    },
  ],
  receiving_account_id: [{ required: true, message: '请选择打款到的收款账户', trigger: 'change' }],
  payer_account_id: [{ required: true, message: '请选择付款账号', trigger: 'change' }],
  paid_at: [{ required: true, message: '请选择打款时间', trigger: 'change' }],
  proof_image: [{ required: true, message: '请上传转账截图', trigger: 'change' }],
}
const selectedReceiving = computed(() => receivingAccounts.value.find((a) => a.id === form.receiving_account_id) ?? null)
const selectedPayer = computed(() => payerAccounts.value.find((a) => a.id === form.payer_account_id) ?? null)

async function loadAccounts() {
  const [receiving, payers] = await Promise.all([payerAccountApi.receivingAccounts(), payerAccountApi.list()])
  receivingAccounts.value = receiving
  payerAccounts.value = payers
}

async function openDialog() {
  await loadAccounts()
  if (receivingAccounts.value.length === 0) {
    ElMessageBox.alert('平台还没有给你分配收款账户，请联系平台。', '暂时不能提交', { type: 'warning' })
    return
  }
  if (approvedPayers.value.length === 0) {
    try {
      await ElMessageBox.confirm('还没有审核通过的付款账号。先添加你打款用的账号，平台审核通过后才能提交充值申请。', '先添加付款账号', {
        confirmButtonText: '去添加',
        type: 'info',
      })
      router.push({ name: 'payer-accounts' })
    } catch {
      // 取消
    }
    return
  }
  Object.assign(form, {
    amount: '',
    proof_image: null,
    transfer_no: '',
    receiving_account_id: receivingAccounts.value.length === 1 ? receivingAccounts.value[0].id : null,
    payer_account_id: approvedPayers.value.length === 1 ? approvedPayers.value[0].id : null,
    paid_at: '',
    remark: '',
  })
  dialogVisible.value = true
}

async function submit() {
  const valid = await formRef.value?.validate().catch(() => false)
  if (!valid) {
    return
  }
  saving.value = true
  try {
    await rechargeApi.submit({ ...form, proof_image: form.proof_image ?? '' })
    ElMessage.success('已提交，等待平台审核')
    dialogVisible.value = false
    await list.search()
  } finally {
    saving.value = false
  }
}

const accountText = (a: PaymentAccount | null) =>
  a === null ? '-' : `${a.type_label} ${a.account_name} ${a.account_no}${a.bank_name ? `（${a.bank_name}）` : ''}`

// ---- 支付宝转账 ----
const options = ref<OnlinePaymentOptions | null>(null)
const payments = usePagedList<OnlinePayment, object>(onlinePaymentApi.list, {})
const transferForm = reactive({ alipay_order_no: '', amount: '' })
const transferring = ref(false)

async function submitTransfer() {
  if (!/^[0-9A-Za-z]{10,64}$/.test(transferForm.alipay_order_no.trim())) {
    ElMessage.error('请填写支付宝账单里这笔转账的「订单号」')
    return
  }
  if (!/^\d+(\.\d{1,2})?$/.test(transferForm.amount) || Number(transferForm.amount) <= 0) {
    ElMessage.error('请填写实际转账金额，最多两位小数')
    return
  }
  transferring.value = true
  try {
    const p = await onlinePaymentApi.create({ alipay_order_no: transferForm.alipay_order_no.trim(), amount: transferForm.amount })
    if (p.status === 'paid') {
      ElMessage.success(`已到账 ${money(p.pay_amount)}`)
      Object.assign(transferForm, { alipay_order_no: '', amount: '' })
    } else {
      ElMessage.warning(p.check_message ?? '暂未查到到账，可以稍后重新查询')
    }
    await payments.search()
  } finally {
    transferring.value = false
  }
}

async function recheck(row: OnlinePayment) {
  const p = await onlinePaymentApi.check(row.id)
  if (p.status === 'paid') {
    ElMessage.success(`已到账 ${money(p.pay_amount)}`)
  } else {
    ElMessage.warning(p.check_message ?? '暂未查到到账')
  }
  await payments.load()
}

async function cancelPayment(row: OnlinePayment) {
  try {
    await ElMessageBox.confirm(`取消支付单 ${row.order_no}？取消后再提交同一个支付宝订单号会重新查询。`, '取消', { type: 'warning' })
  } catch {
    return
  }
  await onlinePaymentApi.cancel(row.id)
  ElMessage.success('已取消')
  await payments.load()
}

onMounted(async () => {
  list.load()
  options.value = await onlinePaymentApi.options()
  if (options.value.enabled) {
    payments.load()
  }
})
</script>

<template>
  <el-card shadow="never">
    <el-tabs v-model="tab">
      <el-tab-pane label="线下打款" name="offline">
        <el-alert
          type="info"
          :closable="false"
          show-icon
          title="用审核通过的付款账号转账到平台分配的收款账户后提交充值申请，平台核对到账后审核通过，金额进入可用余额。"
          class="block"
        />
        <div class="toolbar">
          <el-button type="primary" :icon="Plus" @click="openDialog">提交充值申请</el-button>
          <el-button @click="router.push({ name: 'payer-accounts' })">管理付款账号</el-button>
        </div>

        <el-table v-loading="loading" :data="rows" border>
          <el-table-column prop="id" label="申请编号" width="90" />
          <el-table-column label="金额" width="120">
            <template #default="{ row }">{{ money(row.amount) }}</template>
          </el-table-column>
          <el-table-column label="付款账号" min-width="200">
            <template #default="{ row }">{{ accountText(row.payer) }}</template>
          </el-table-column>
          <el-table-column label="收款账户" min-width="200">
            <template #default="{ row }">{{ accountText(row.receiving) }}</template>
          </el-table-column>
          <el-table-column label="打款时间" width="170">
            <template #default="{ row }">{{ row.paid_at ?? '-' }}</template>
          </el-table-column>
          <el-table-column label="凭证" width="80">
            <template #default="{ row }">
              <!-- 早期的申请填的是网盘链接，不是图片，打不开时退回成链接 -->
              <el-image :src="row.proof_image" :preview-src-list="[row.proof_image]" preview-teleported fit="cover" class="proof">
                <template #error>
                  <el-link :href="row.proof_image" target="_blank" type="primary">查看</el-link>
                </template>
              </el-image>
            </template>
          </el-table-column>
          <el-table-column label="状态" width="90">
            <template #default="{ row }"><StatusTag :map="rechargeRequestStatusLabels" :value="row.status" /></template>
          </el-table-column>
          <el-table-column label="备注 / 驳回原因" min-width="160">
            <template #default="{ row }">
              <div v-if="row.remark">{{ row.remark }}</div>
              <div v-if="row.reject_reason" class="danger">驳回：{{ row.reject_reason }}</div>
              <span v-if="!row.remark && !row.reject_reason">-</span>
            </template>
          </el-table-column>
          <el-table-column prop="created_at" label="提交时间" width="170" />
        </el-table>

        <el-pagination
          v-model:current-page="page"
          v-model:page-size="perPage"
          class="pagination"
          layout="total, sizes, prev, pager, next"
          :total="total"
          @current-change="list.load"
          @size-change="list.search"
        />
      </el-tab-pane>

      <el-tab-pane v-if="options?.enabled" label="支付宝转账" name="alipay">
        <div class="transfer">
          <div class="qr">
            <el-image v-if="options.qr_code_url" :src="options.qr_code_url" fit="contain" class="qr-image" />
            <div>收款账号：{{ options.receive_account }} <el-button link type="primary" @click="copyText(options.receive_account ?? '')">复制</el-button></div>
            <div>收款人：{{ options.receive_name }}</div>
            <div class="muted">单笔 {{ options.min_amount }} ~ {{ options.max_amount }} 元</div>
          </div>
          <el-form label-width="110px" class="transfer-form" @submit.prevent="submitTransfer">
            <el-alert
              type="info"
              :closable="false"
              show-icon
              title="用支付宝扫左边的收款码转账，转完在支付宝「账单」里点开这笔转账，复制「订单号」，连同实际转账金额提交，查到即到账。"
              class="block"
            />
            <el-form-item label="支付宝订单号">
              <el-input v-model="transferForm.alipay_order_no" maxlength="64" placeholder="账单详情里的「订单号」" />
            </el-form-item>
            <el-form-item label="转账金额">
              <el-input v-model="transferForm.amount" placeholder="和实际转账金额完全一致">
                <template #prepend>¥</template>
              </el-input>
            </el-form-item>
            <el-form-item>
              <el-button type="primary" native-type="submit" :loading="transferring">已转账，查询到账</el-button>
            </el-form-item>
          </el-form>
        </div>

        <el-table v-loading="payments.loading.value" :data="payments.rows.value" border>
          <el-table-column prop="order_no" label="支付单号" width="200" />
          <el-table-column prop="alipay_order_no" label="支付宝订单号" min-width="220" />
          <el-table-column label="金额" width="110">
            <template #default="{ row }">{{ money(row.status === 'paid' ? row.pay_amount : row.amount) }}</template>
          </el-table-column>
          <el-table-column label="状态" width="90">
            <template #default="{ row }"><StatusTag :map="onlinePaymentStatusLabels" :value="row.status" /></template>
          </el-table-column>
          <el-table-column label="说明" min-width="220">
            <template #default="{ row }">{{ row.status === 'paid' ? `${row.paid_at} 到账` : (row.check_message ?? '-') }}</template>
          </el-table-column>
          <el-table-column prop="created_at" label="提交时间" width="170" />
          <el-table-column label="操作" width="150" fixed="right">
            <template #default="{ row }">
              <template v-if="row.status === 'pending'">
                <el-button link type="primary" @click="recheck(row as OnlinePayment)">重新查询</el-button>
                <el-button link type="danger" @click="cancelPayment(row as OnlinePayment)">取消</el-button>
              </template>
            </template>
          </el-table-column>
        </el-table>
        <el-pagination
          v-model:current-page="payments.page.value"
          v-model:page-size="payments.perPage.value"
          class="pagination"
          layout="total, prev, pager, next"
          :total="payments.total.value"
          @current-change="payments.load"
        />
      </el-tab-pane>
    </el-tabs>
  </el-card>

  <el-dialog v-model="dialogVisible" title="提交充值申请" width="560px" @closed="formRef?.clearValidate()">
    <el-form ref="formRef" :model="form" :rules="rules" label-width="100px">
      <el-form-item label="收款账户" prop="receiving_account_id">
        <el-select v-model="form.receiving_account_id" placeholder="你打款到的平台账户" style="width: 100%">
          <el-option v-for="a in receivingAccounts" :key="a.id" :label="`${a.type_label} - ${a.account_name}`" :value="a.id" />
        </el-select>
        <div v-if="selectedReceiving" class="tip">
          {{ selectedReceiving.type_label }}：{{ selectedReceiving.account_name }}，{{ selectedReceiving.account_no }}
          <template v-if="selectedReceiving.bank_name">，{{ selectedReceiving.bank_name }}</template>
          <template v-if="selectedReceiving.remark"><br />{{ selectedReceiving.remark }}</template>
        </div>
      </el-form-item>
      <el-form-item label="付款账号" prop="payer_account_id">
        <el-select v-model="form.payer_account_id" placeholder="你打款用的账号" style="width: 100%">
          <el-option v-for="a in approvedPayers" :key="a.id" :label="`${a.type_label} - ${a.account_name}`" :value="a.id" />
        </el-select>
        <div v-if="selectedPayer" class="tip">
          {{ selectedPayer.account_no }}<template v-if="selectedPayer.bank_name">，{{ selectedPayer.bank_name }}</template>
        </div>
      </el-form-item>
      <el-form-item label="充值金额" prop="amount">
        <el-input v-model="form.amount" placeholder="与实际转账金额一致">
          <template #prepend>¥</template>
        </el-input>
      </el-form-item>
      <el-form-item label="打款时间" prop="paid_at">
        <el-date-picker
          v-model="form.paid_at"
          type="datetime"
          value-format="YYYY-MM-DD HH:mm:ss"
          :disabled-date="(d: Date) => d.getTime() > Date.now()"
          placeholder="实际打款的时间"
          style="width: 100%"
        />
      </el-form-item>
      <el-form-item label="转账凭证" prop="proof_image">
        <ImageUpload v-model="form.proof_image" :upload="uploadApi.image" />
      </el-form-item>
      <el-form-item label="转账流水号" prop="transfer_no">
        <el-input v-model="form.transfer_no" maxlength="64" placeholder="选填，便于平台核对" />
      </el-form-item>
      <el-form-item label="打款备注" prop="remark">
        <el-input v-model="form.remark" maxlength="255" placeholder="选填" />
      </el-form-item>
    </el-form>
    <template #footer>
      <el-button @click="dialogVisible = false">取消</el-button>
      <el-button type="primary" :loading="saving" @click="submit">提交</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.proof {
  width: 40px;
  height: 40px;
  border-radius: 4px;
}

.block,
.toolbar {
  margin-bottom: 16px;
}

.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.tip,
.muted {
  color: #909399;
  font-size: 12px;
  line-height: 1.6;
}

.danger {
  color: #f56c6c;
}

.transfer {
  display: flex;
  gap: 32px;
  margin-bottom: 16px;
}

.qr {
  display: flex;
  flex-direction: column;
  gap: 4px;
  font-size: 14px;
}

.qr-image {
  width: 200px;
  height: 200px;
  border: 1px solid #ebeef5;
}

.transfer-form {
  flex: 1;
  max-width: 520px;
}
</style>
