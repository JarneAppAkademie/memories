<template>
  <div class="year-strip hide-scrollbar" v-if="years.length > 1 || selected" ref="strip">
    <NcButton
      v-if="selected"
      class="year-btn"
      :aria-label="t('memories', 'All years')"
      variant="tertiary"
      @click="openYear(null)"
    >
      <template #icon> <CloseIcon :size="18" /> </template>
      {{ t('memories', 'All years') }}
    </NcButton>
    <NcButton
      v-for="y of years"
      :key="y.year"
      class="year-btn"
      :class="{ active: y.year === selected }"
      :title="n('memories', '{n} item', '{n} items', y.count, { n: y.count })"
      :variant="y.year === selected ? 'primary' : 'secondary'"
      @click="openYear(y.year)"
    >
      {{ y.year }}
    </NcButton>
  </div>
</template>

<script setup lang="ts">
import { computed, onMounted, useTemplateRef, watch } from 'vue';
import { useRoute, useRouter } from 'vue-router';

import NcButton from '@nextcloud/vue/components/NcButton';

import { t, n } from '@services/l10n';
import { routes } from '@services/router';
import { routeYear, timelineYears } from '@services/years';

import CloseIcon from 'vue-material-design-icons/Close.vue';

const route = useRoute();
const router = useRouter();

const strip = useTemplateRef<HTMLDivElement>('strip');

const years = timelineYears;
const selected = computed(() => routeYear(route));

onMounted(scrollToActive);

watch([selected, () => years.value.length], scrollToActive, { flush: 'post' });

/** Open the year view, or the full timeline for null */
function openYear(year: number | null) {
  const query = { ...route.query, year: year ? String(year) : undefined };
  void router.push({ name: routes.Base.name, query });
}

/** Center the selected year without scrolling the timeline */
function scrollToActive() {
  const el = strip.value;
  const active = el?.querySelector<HTMLElement>('.active');
  if (el && active) el.scrollLeft = active.offsetLeft - (el.clientWidth - active.offsetWidth) / 2;
}
</script>

<style lang="scss" scoped>
.year-strip {
  position: relative;
  display: flex;
  gap: 4px;
  overflow-x: auto;
  white-space: nowrap;
  padding: 4px 10px;

  .year-btn {
    flex-shrink: 0;
    min-height: unset;
    font-size: 0.9em;
  }

  @media (min-width: 769px) {
    margin-right: 44px;
  }
}
</style>
