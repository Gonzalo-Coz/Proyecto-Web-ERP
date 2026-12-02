<script setup lang="ts">
// Punto de entrada: el layout lo decide cada ruta (meta.layout).
// ToastHost es global (CONS-004): notificaciones unificadas en todo el ERP.
import ToastHost from '@/components/ui/ToastHost.vue'
</script>

<template>
  <!--
    keep-alive conserva en memoria cada vista ya visitada: al volver a ella
    se muestra al instante con sus datos previos (sin "minicorte" de carga).
    Los datos se refrescan en segundo plano desde onActivated de cada vista.
    Se excluyen login y not-found (no conviene cachearlas).
  -->
  <RouterView v-slot="{ Component }">
    <keep-alive :max="15" :exclude="['LoginView', 'NotFoundView']">
      <component :is="Component" />
    </keep-alive>
  </RouterView>
  <ToastHost />
</template>
