<template>
  <ErrorPage :code="500" title-key="core.error.serverErrorTitle" desc-key="core.error.serverErrorDesc" />
</template>

<script setup lang="ts">
import ErrorPage from './ErrorPage.vue'
</script>
