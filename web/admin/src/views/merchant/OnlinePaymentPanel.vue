<script setup lang="ts">
import { money, onlinePaymentStatusLabels, StatusTag, usePagedList } from '@platform/shared'
import { ElMessage } from 'element-plus'
import { computed, onMounted, ref } from 'vue'
import { type AlipayLogEntry, type OnlinePayment, onlinePaymentApi } from '@/api/admin'
import { usePermissionStore } from '@/stores/permission'

/**
 * 支付宝转账加款单：商户提交支付宝订单号后自动查到账；没自动入账的（金额填错、支付宝入账晚），
 * 在这里「查找到账记录」选一条按流水金额入账，或者核实后写备注直接确认。
 */
const permission = usePermissionStore()
const canConfirm = computed(() => permission.can('recharge.manage'))
const list = usePagedList<OnlinePayment, { status: string; keyword: string }>(onlinePaymentApi.list, { status: 'pending', keyword: '' }, 20)
const { rows, total, page, perPage, loading, filters } = list

const confirmVisible = ref(false)
const target = ref<OnlinePayment | null>(null)
const candidates = ref<AlipayLogEntry[]>([])
const searching = ref(false)
const selectedLogId = ref('')
const remark = ref('')
const confirming = ref(false)

async function openConfirm(row: OnlinePayment) {
  target.value = row
  candidates.value = []
  selectedLogId.value = ''
  remark.value = ''
  confirmVisible.value = true
  searching.value = true
  try {
    candidates.value = await onlinePaymentApi.candidates(row.id)
  } finally {
    searching.value = false
  }
}

async function confirm() {
  if (selectedLogId.value === '' && remark.value.trim() === '') {
    ElMessage.error('没有选到账记录时必须写备注，说明在哪里核实了到账')
    return
  }
  confirming.value = true
  try {
    const p = await onlinePaymentApi.confirm(target.value!.id, {
      account_log_id: selectedLogId.value || undefined,
      remark: remark.value.trim() || undefined,
    })
    ElMessage.success(`已入账 ${money(p.pay_amount)}`)
    confirmVisible.value = false
    await list.load()
  } finally {
    confirming.value = false
  }
}

onMounted(async () => {
  await permission.load()
  list.load()
})
</script>

<template>
  <el-form inline @submit.prevent="list.search">
    <el-form-item>
      <el-radio-group v-model="filters.status" @change="list.search">
        <el-radio-button value="pending">未到账</el-radio-button>
        <el-radio-button value="paid">已到账</el-radio-button>
        <el-radio-button value="cancelled">已取消</el-radio-button>
        <el-radio-button value="">全部</el-radio-button>
      </el-radio-group>
    </el-form-item>
    <el-form-item>
      <el-input v-model="filters.keyword" placeholder="支付单号 / 支付宝订单号" clearable style="width: 240px" />
    </el-form-item>
    <el-form-item>
      <el-button type="primary" native-type="submit">查询</el-button>
    </el-form-item>
  </el-form>

  <el-table v-loading="loading" :data="rows" border>
    <el-table-column label="支付单号 / 支付宝订单号" min-width="230">
      <template #default="{ row }">
        <div>{{ row.order_no }}</div>
        <div class="muted">{{ row.alipay_order_no }}</div>
      </template>
    </el-table-column>
    <el-table-column label="商户" width="170">
      <template #default="{ row }">
        <router-link :to="{ name: 'merchant-detail', params: { id: row.merchant_id } }">#{{ row.merchant_id }}</router-link>
        {{ row.merchant_phone ?? row.merchant_email ?? '' }}
      </template>
    </el-table-column>
    <el-table-column label="金额" width="140" align="right">
      <template #default="{ row }">
        <div>{{ money(row.amount) }}</div>
        <div v-if="row.status === 'paid' && row.pay_amount !== row.amount" class="muted">入账 {{ money(row.pay_amount) }}</div>
      </template>
    </el-table-column>
    <el-table-column label="收款账户" min-width="150">
      <template #default="{ row }">{{ row.alipay_account_name ?? row.receive_account }}</template>
    </el-table-column>
    <el-table-column label="状态" width="90">
      <template #default="{ row }"><StatusTag :map="onlinePaymentStatusLabels" :value="row.status" /></template>
    </el-table-column>
    <el-table-column label="说明" min-width="220">
      <template #default="{ row }">
        <template v-if="row.status === 'paid'">
          {{ row.confirm_type === 'auto' ? '自动到账' : `${row.confirmer_name ?? '-'} 确认入账` }} · {{ row.paid_at }}
          <div v-if="row.remark" class="muted">{{ row.remark }}</div>
        </template>
        <template v-else>{{ row.check_message ?? '-' }}</template>
      </template>
    </el-table-column>
    <el-table-column prop="created_at" label="提交时间" width="170" />
    <el-table-column v-if="canConfirm" label="操作" width="120" fixed="right">
      <template #default="{ row }">
        <el-button v-if="row.status !== 'paid'" link type="primary" @click="openConfirm(row as OnlinePayment)">查找到账记录</el-button>
      </template>
    </el-table-column>
  </el-table>

  <el-pagination
    v-model:current-page="page"
    v-model:page-size="perPage"
    class="pagination"
    layout="total, prev, pager, next"
    :total="total"
    @current-change="list.load"
  />

  <el-dialog v-model="confirmVisible" :title="`确认入账 - ${target?.order_no ?? ''}`" width="720px">
    <p class="muted">
      支付宝订单号 {{ target?.alipay_order_no }}，商户填的金额 {{ money(target?.amount ?? '0') }}。
      选一条到账记录按流水金额入账；查不到但已在支付宝里核实到账的，不选记录、写明备注直接确认（按商户填的金额）。
    </p>
    <el-table v-loading="searching" :data="candidates" border highlight-current-row @current-change="(r: AlipayLogEntry | null) => { selectedLogId = r?.account_log_id ?? '' }">
      <el-table-column width="50">
        <template #default="{ row }"><el-radio v-model="selectedLogId" :value="row.account_log_id">&nbsp;</el-radio></template>
      </el-table-column>
      <el-table-column prop="account_log_id" label="流水号" min-width="160" />
      <el-table-column label="金额" width="110" align="right">
        <template #default="{ row }">{{ money(row.amount) }}</template>
      </el-table-column>
      <el-table-column prop="trans_at" label="入账时间" width="170" />
      <el-table-column label="付款方 / 备注" min-width="160">
        <template #default="{ row }">{{ row.payer_account ?? '-' }} {{ row.memo ?? '' }}</template>
      </el-table-column>
      <template #empty>没有查到这个订单号还没入过账的收入流水</template>
    </el-table>
    <el-input v-model="remark" class="remark" maxlength="255" placeholder="备注（不选到账记录时必填）" />
    <template #footer>
      <el-button @click="confirmVisible = false">取消</el-button>
      <el-button type="primary" :loading="confirming" @click="confirm">确认入账</el-button>
    </template>
  </el-dialog>
</template>

<style scoped>
.pagination {
  justify-content: flex-end;
  margin-top: 16px;
}

.muted {
  color: #909399;
  font-size: 12px;
}

.remark {
  margin-top: 12px;
}
</style>
