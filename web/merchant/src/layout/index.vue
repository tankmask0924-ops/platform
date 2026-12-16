<script setup lang="ts">
import { AppLayout, ChangePasswordDialog } from '@platform/shared'
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { changePassword } from '@/api/auth'
import { useAccountStore } from '@/stores/account'
import { useAuthStore } from '@/stores/auth'
import { menus } from './menus'
import { useSiteStore } from '@/stores/site'

const auth = useAuthStore()
const router = useRouter()
const site = useSiteStore()
const passwordDialog = ref(false)

function logout() {
  auth.clear()
  useAccountStore().reset()
  router.push({ name: 'login' })
}
</script>

<template>
  <AppLayout :title="site.name" :menus="menus" :username="auth.username" @logout="logout" @change-password="passwordDialog = true" />
  <ChangePasswordDialog v-model="passwordDialog" :submit="changePassword" @changed="auth.setToken" />
</template>
