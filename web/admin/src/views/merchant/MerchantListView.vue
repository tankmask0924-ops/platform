<script setup lang="ts">
import { isNegative, labelOf, merchantStatusLabels, merchantTypeLabels, money, StatusTag, toOptions, usePagedList } from '@platform/shared'
import { ElMessage, ElMessageBox } from 'element-plus'
import { ArrowDown } from '@element-plus/icons-vue'
import { computed, onMounted, ref } from 'vue'
import { useRouter } from 'vue-router'
import { alipayAccountApi, type Merchant, merchantApi, type ReceivingAccount, receivingAccountApi } from '@/api/admin'
import { useLevels } from '@/composables/useLevels'
import { usePermissionStore } from '@/stores/permission'

const router = useRouter()
const permission = usePermissionStore()
const canManage = computed(() => permission.can('merchant.manage'))
const canCredit = computed(() => permission.can('merchant.credit'))
const canFunding = computed(() => permission.can('funding.config'))

const list = usePagedList<Merchant, { keyword: string; status: string }>(merchantApi.list, { keyword: '', status: '' })
const { rows, total, page, perPage, loading, filters } = list
const { ensure, levelName } = useLevels()

const label = (row: Merchant) => row.name ?? row.phone ?? row.email ?? `#${row.id}`

function open(id: number) {
  router.push({ name: 'merchant-detail', params: { id } })
}

// ---- 授信 ----
async function setCredit(row: Merchant) {
  let value: string
  try {
    const result = await ElMessageBox.prompt(
      `可用额度 = 可用余额 + 授信额度，下单时可用余额最低可以到负的授信额度。调低到比当前欠款还少也可以，已有欠款不动，还到授信线以上之前不能下单。`,
      `「${label(row)}」的授信额度（元）`,
      {
        inputValue: row.credit_limit ?? '0.00',
        inputPattern: /^\d{1,8}(\.\d{1,2})?$/,
        inputErrorMessage: '0 ~ 10000000，最多两位小数',
      },
    )
    value = result.value
  } catch {
    return
  }
  const result = await merchantApi.setCredit(row.id, value)
  ElMessage.success(`已设置，可用额度 ${money(result.spendable_balance)}`)
  await list.load()
}

// ---- 收款配置：线下打款能选哪些收款账户、支付宝转账用哪个账户 ----
const receivingVisible = ref(false)
const receivingMerchant = ref<Merchant | null>(null)
const receivingAccounts = ref<ReceivingAccount[]>([])
const receivingIds = ref<number[]>([])
const alipayAccounts = ref<{ id: number; name: string; account: string; status: string }[]>([])
const alipayAccountId = ref<number | null>(null)
const receivingSaving = ref(false)

async function openReceiving(row: Merchant) {
  const [accounts, alipay] = await Promise.all([receivingAccountApi.forMerchant(row.id), alipayAccountApi.forMerchant(row.id)])
  receivingMerchant.value = row
  receivingAccounts.value = accounts
  receivingIds.value = accounts.filter((a) => a.assigned).map((a) => a.id)
  alipayAccounts.value = alipay.accounts
  alipayAccountId.value = alipay.alipay_account_id
  receivingVisible.value = true
}

async function saveReceiving() {
  receivingSaving.value = true
  try {
    await Promise.all([
      receivingAccountApi.assignToMerchant(receivingMerchant.value!.id, receivingIds.value),
      alipayAccountApi.bindMerchant(receivingMerchant.value!.id, alipayAccountId.value),
    ])
    ElMessage.success('已保存')
    receivingVisible.value = false
  } finally {
    receivingSaving.value = false
  }
}

// ---- 重置密码 / 停用 / 删除 ----
async function resetPassword(row: Merchant) {
  let password: string
  try {
    const result = await ElMessageBox.prompt(`给「${label(row)}」设置新的登录密码，对方之前的登录会立即失效。`, '重置密码', {
      inputType: 'password',
      inputValidator: (v) => (v && v.length >= 8) || '密码至少 8 位',
    })
    password = result.value
  } catch {
    return
  }
  await merchantApi.resetPassword(row.id, password)
  ElMessage.success('密码已重置，请把新密码告诉对方')
}

async function toggleStatus(row: Merchant) {
  const next = row.status === 'active' ? 'disabled' : 'active'
  try {
    await ElMessageBox.confirm(
      next === 'disabled'
        ? `停用后「${label(row)}」不能登录商户后台，开放接口不能下单；在途订单照常处理完。确定停用吗？`
        : `确定启用「${label(row)}」吗？`,
      next === 'disabled' ? '停用商户' : '启用商户',
      { type: 'warning' },
    )
  } catch {
    return
  }
  await merchantApi.setStatus(row.id, next)
  ElMessage.success(next === 'disabled' ? '已停用' : '已启用')
  await list.load()
}

async function removeMerchant(row: Merchant) {
  try {
    await ElMessageBox.confirm(
      `删除后「${label(row)}」从列表里消失，立即退出登录、开放接口不能再调用；历史订单、流水还能查到，手机号和邮箱可以重新注册。` +
        '要求可用余额、冻结余额都是 0，且没有处理中 / 异常的订单、待审核的充值申请、未到账的支付宝转账、待到账的返佣、处理中的售后。确定删除吗？',
      '删除商户',
      { type: 'warning', confirmButtonText: '删除', confirmButtonClass: 'el-button--danger' },
    )
  } catch {
    return
  }
  await merchantApi.remove(row.id)
  ElMessage.success('已删除')
  await list.load()
}

function onCommand(command: string, row: Merchant) {
  const actions: Record<string, (row: Merchant) => unknown> = {
    password: resetPassword,
    status: toggleStatus,
    remove: removeMerchant,
  }
  actions[command]?.(row)
}

onMounted(async () => {
  await permission.load()
  list.load()
  ensure()
})
</script>

<template>
  <el-card shadow="never">
    <el-form inline @submit.prevent="list.search">
      <el-form-item>
        <el-input v-model="filters.keyword" placeholder="ID / 手机号 / 邮箱 / 公司名称" clearable style="width: 240px" />
      </el-form-item>
      <el-form-item>
        <el-select v-model="filters.status" placeholder="全部状态" clearable style="width: 120px">
          <el-option v-for="o in toOptions(merchantStatusLabels)" :key="o.value" v-bind="o" />
        </el-select>
      </el-form-item>
      <el-form-item>
        <el-button type="primary" native-type="submit">查询</el-button>
      </el-form-item>
    </el-form>

    <el-table v-loading="loading" :data="rows" border>
      <el-table-column prop="id" label="ID" width="70" />
      <el-table-column label="商户名称" min-width="120" show-overflow-tooltip>
        <template #default="{ row }">
          <div class="ellipsis">{{ row.name ?? '-' }}</div>
          <div class="muted">{{ labelOf(merchantTypeLabels, row.type) }}</div>
        </template>
      </el-table-column>
      <el-table-column label="手机号 / 邮箱" min-width="140" show-overflow-tooltip>
        <template #default="{ row }">
          <div class="ellipsis">{{ row.phone ?? '-' }}</div>
          <div v-if="row.email" class="muted ellipsis">{{ row.email }}</div>
        </template>
      </el-table-column>
      <el-table-column label="可用余额" width="130" align="right">
        <template #default="{ row }">
          <span :class="{ negative: isNegative(row.available_balance) }">{{ money(row.available_balance) }}</span>
          <div v-if="Number(row.frozen_balance) > 0" class="muted">冻结 {{ money(row.frozen_balance) }}</div>
        </template>
      </el-table-column>
      <el-table-column label="授信 / 可用额度" width="150" align="right">
        <template #default="{ row }">
          <template v-if="Number(row.credit_limit) > 0">
            <div>{{ money(row.credit_limit) }}</div>
            <div :class="isNegative(row.spendable_balance) ? 'negative' : 'muted'">可用 {{ money(row.spendable_balance) }}</div>
          </template>
          <span v-else class="muted">-</span>
        </template>
      </el-table-column>
      <el-table-column label="今日消费" width="110" align="right">
        <template #default="{ row }">{{ money(row.today_consumed) }}</template>
      </el-table-column>
      <el-table-column label="累计消费" width="130" align="right">
        <template #default="{ row }">{{ money(row.total_consumed) }}</template>
      </el-table-column>
      <el-table-column label="状态" width="90">
        <template #default="{ row }"><StatusTag :map="merchantStatusLabels" :value="row.status" /></template>
      </el-table-column>
      <el-table-column label="等级" width="100">
        <template #default="{ row }">{{ levelName(row.level_id) }}</template>
      </el-table-column>
      <el-table-column label="登录验证" width="100">
        <template #default="{ row }">{{ row.sms_login_enabled ? '短信' : '密码' }}</template>
      </el-table-column>
      <el-table-column prop="created_at" label="注册时间" width="170" />
      <el-table-column label="操作" width="280" fixed="right">
        <template #default="{ row }">
          <el-button link type="primary" @click="open(row.id)">{{ row.status === 'pending' ? '审核' : '详情' }}</el-button>
          <el-button v-if="canCredit" link type="primary" @click="setCredit(row as Merchant)">授信</el-button>
          <el-button v-if="canFunding" link type="primary" @click="openReceiving(row as Merchant)">收款配置</el-button>
          <el-dropdown v-if="canManage" class="more" trigger="click" @command="(c: string) => onCommand(c, row as Merchant)">
            <el-button link type="primary">更多<el-icon class="el-icon--right"><ArrowDown /></el-icon></el-button>
            <template #dropdown>
              <el-dropdown-menu>
                <el-dropdown-item command="password">重置密码</el-dropdown-item>
                <el-dropdown-item v-if="row.status === 'active' || row.status === 'disabled'" command="status">
                  {{ row.status === 'active' ? '停用' : '启用' }}
                </el-dropdown-item>
                <el-dropdown-item command="remove" divided><span class="negative">删除</span></el-dropdown-item>
              </el-dropdown-menu>
            </template>
          </el-dropdown>
        </template>
      </el-table-column>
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
  </el-card>

  <el-dialog v-model="receivingVisible" :title="`收款配置 - ${receivingMerchant ? label(receivingMerchant) : ''}`" width="620px">
    <h4 class="section">线下打款：能选的收款账户</h4>
    <p class="muted">一个都不勾，这个商户就不能提交充值申请。停用的账户勾上了商户也看不到。</p>
    <el-checkbox-group v-model="receivingIds" class="accounts">
      <el-checkbox v-for="a in receivingAccounts" :key="a.id" :value="a.id">
        {{ a.type_label }} - {{ a.account_name }} {{ a.account_no }}
        <el-tag v-if="a.status === 'disabled'" size="small" type="info">已停用</el-tag>
      </el-checkbox>
    </el-checkbox-group>
    <p v-if="receivingAccounts.length === 0" class="muted">还没有收款账户，先到「收款配置」页面添加。</p>

    <h4 class="section">支付宝转账加款：用哪个账户</h4>
    <el-select v-model="alipayAccountId" clearable placeholder="不开通" style="width: 100%">
      <el-option
        v-for="a in alipayAccounts"
        :key="a.id"
        :label="`${a.name}（${a.account}）${a.status === 'disabled' ? ' - 已停用' : ''}`"
        :value="a.id"
      />
    </el-select>
    <template #footer>
      <el-button @click="receivingVisible = false">取消</el-button>
      <el-button type="primary" :loading="receivingSaving" @click="saveReceiving">保存</el-button>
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

.negative {
  color: #f56c6c;
}

.ellipsis {
  overflow: hidden;
  white-space: nowrap;
  text-overflow: ellipsis;
}

/* el-dropdown 是 inline-flex，跟旁边的链接按钮基线不一致会往上飘；间距也补成和按钮之间一样的 12px */
.more {
  margin-left: 12px;
  vertical-align: middle;
}

.section {
  margin: 0 0 8px;
}

.section:not(:first-child) {
  margin-top: 20px;
}

.accounts {
  display: flex;
  flex-direction: column;
}
</style>
