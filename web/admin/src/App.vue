<script setup lang="ts">
import { watch } from 'vue'
import { useRoute } from 'vue-router'
import { useSiteStore } from '@/stores/site'

// 系统名称加载完、或者在后台改了之后，浏览器标题跟着变（切换页面时由路由守卫设置）
const route = useRoute()
const site = useSiteStore()
watch(
  () => site.name,
  (name) => {
    document.title = route.meta.title ? `${route.meta.title} - ${name}` : name
  },
)
site.load()
</script>

<template>
  <router-view />
</template>
