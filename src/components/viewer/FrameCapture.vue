<template>
  <div class="frame-capture" @pointerdown.stop @touchstart.stop @wheel.stop>
    <div class="top">
      <NcButton variant="tertiary-no-background" :aria-label="t('memories', 'Close')" @click="close">
        <template #icon>
          <CloseIcon :size="24" />
        </template>
      </NcButton>
      <span class="title">{{ t('memories', 'Save frame') }}</span>
      <NcButton variant="primary" :disabled="saving" @click="save">
        {{ t('memories', 'Save') }}
      </NcButton>
    </div>

    <div class="bottom">
      <div class="time">{{ timeStr }}</div>
      <div class="controls">
        <NcButton variant="tertiary-no-background" :aria-label="t('memories', 'Previous frame')" @click="step(-1)">
          <template #icon>
            <ChevronLeftIcon :size="28" />
          </template>
        </NcButton>

        <div class="strip-outer">
          <div ref="strip" class="strip" @scroll.passive="onScroll" @wheel.prevent="onWheel">
            <div class="track" :style="{ width: `${duration * pxPerSec}px`, margin: `0 ${stripWidth / 2}px` }">
              <div
                v-for="(cue, i) of cues"
                :key="i"
                class="cue"
                :style="{
                  left: `${cue.startTime * pxPerSec}px`,
                  width: `${(cue.endTime - cue.startTime) * pxPerSec}px`,
                }"
              >
                <div
                  v-for="j of Math.ceil(((cue.endTime - cue.startTime) * pxPerSec) / (cue.w * thumbScale(cue)))"
                  :key="j"
                  class="thumb"
                  :style="{ width: `${cue.w * thumbScale(cue)}px` }"
                >
                  <div
                    class="sprite"
                    :style="{
                      width: `${cue.w}px`,
                      height: `${cue.h}px`,
                      backgroundImage: `url('${cue.url}')`,
                      backgroundPosition: `-${cue.x}px -${cue.y}px`,
                      transform: `scale(${thumbScale(cue)})`,
                    }"
                  ></div>
                </div>
              </div>
            </div>
          </div>
          <div class="cursor"></div>
        </div>

        <NcButton variant="tertiary-no-background" :aria-label="t('memories', 'Next frame')" @click="step(1)">
          <template #icon>
            <ChevronRightIcon :size="28" />
          </template>
        </NcButton>
      </div>
    </div>
  </div>
</template>

<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import { useRoute } from 'vue-router';

import NcButton from '@nextcloud/vue/components/NcButton';
import axios from '@nextcloud/axios';

import { API } from '@services/API';
import { routeIs } from '@services/router';
import { config } from '@services/user-config';
import { t } from '@services/l10n';
import { showError, showSuccess } from '@services/utils/dialog';
import { isAbortError, useAbort } from '@services/utils/abort-vue';
import { RenewingTimeout } from '@services/utils/renewing-timeout';
import * as dav from '@services/dav';
import * as utils from '@services/utils/common';

import type { IPhoto } from '@typings';
import type { MediaPlayerElement } from 'vidstack/elements';

import CloseIcon from 'vue-material-design-icons/Close.vue';
import ChevronLeftIcon from 'vue-material-design-icons/ChevronLeft.vue';
import ChevronRightIcon from 'vue-material-design-icons/ChevronRight.vue';

type Cue = { startTime: number; endTime: number; url: string; x: number; y: number; w: number; h: number };

const STRIP_HEIGHT = 48;
const DEFAULT_FPS = 30;
const SEEK_TIMEOUT_MS = 2000;

const props = defineProps<{
  photo: IPhoto;
  player: MediaPlayerElement;
}>();

const emit = defineEmits<{
  close: [];
}>();

const route = useRoute();
const abort = useAbort();
const strip = useTemplateRef<HTMLDivElement>('strip');

const time = ref(0);
const duration = ref(0);
const stripWidth = ref(0);
const cues = ref<Cue[]>([]);
const saving = ref(false);

/** Media time of the frame on screen, if the browser reports it */
let frameTime: number | null = null;
let frameCallback = 0;

let seeking = false;
let pendingSeek: number | null = null;
/** Reopens the seek gate if the player never reports the seek as done */
const seekTimer = new RenewingTimeout();

const resizeObserver = new ResizeObserver(() => {
  stripWidth.value = strip.value?.clientWidth ?? 0;
  void nextTick(scrollToTime);
});

const fps = computed(() => props.photo.imageInfo?.exif?.FrameRate || DEFAULT_FPS);

/** Long videos follow the storyboard density, short ones span two strip widths */
const pxPerSec = computed(() => {
  const cue = cues.value[0];
  const sb = cue ? (cue.w * thumbScale(cue)) / (cue.endTime - cue.startTime) : 0;
  return Math.max(sb, (2 * stripWidth.value) / (duration.value || 1));
});

const timeStr = computed(() => {
  const ms = Math.round(time.value * 1000);
  const min = Math.floor(ms / 60000);
  const sec = String(Math.floor((ms % 60000) / 1000)).padStart(2, '0');
  return `${min}:${sec}.${String(ms % 1000).padStart(3, '0')}`;
});

onMounted(() => {
  const { player } = props;
  const signal = abort.signal;

  void player.pause()?.catch(() => undefined);
  time.value = player.currentTime;
  onDurationChange();

  player.addEventListener('seeked', onSeeked, { signal });
  player.addEventListener('error', onSeeked, { signal });
  player.addEventListener('duration-change', onDurationChange, { signal });
  window.addEventListener('keydown', onKeydown, { capture: true, signal });
  resizeObserver.observe(strip.value!);
  watchFrames();
  void loadStoryboard();

  utils.fragment.push(utils.fragment.types.editor);
});

onBeforeUnmount(() => {
  seekTimer.clear();
  resizeObserver.disconnect();
  getVideo()?.cancelVideoFrameCallback?.(frameCallback);
  utils.fragment.pop(utils.fragment.types.editor);
});

utils.useBus('memories:fragment:pop:editor', close);

function close() {
  emit('close');
}

/** Provider element, which may be swapped on HLS failover */
function getVideo(): HTMLVideoElement | null {
  return props.player.querySelector('video');
}

function thumbScale(cue: Cue): number {
  return STRIP_HEIGHT / cue.h;
}

/** Storyboard sprites from go-vod as strip thumbnails */
async function loadStoryboard() {
  if (config.vod_disable) return;

  try {
    const vtt = new URL(API.VIDEO_STORYBOARD(props.photo.fileid, 'storyboard.vtt'), window.location.href);
    const res = await axios.get<string>(vtt.href, { responseType: 'text', signal: abort.signal });
    const re = /([\d:.]+) --> ([\d:.]+)\n(\S+)#xywh=(\d+),(\d+),(\d+),(\d+)/g;
    cues.value = Array.from(res.data.matchAll(re), (m) => ({
      startTime: parseVttTime(m[1]),
      endTime: parseVttTime(m[2]),
      url: new URL(m[3], vtt).href,
      x: Number(m[4]),
      y: Number(m[5]),
      w: Number(m[6]),
      h: Number(m[7]),
    }));
    void nextTick(scrollToTime);
  } catch (e) {
    if (!isAbortError(e)) console.warn('FrameCapture: no storyboard', e);
  }
}

function parseVttTime(s: string): number {
  return s.split(':').reduce((acc, part) => acc * 60 + Number(part), 0);
}

/** Track the media time of each presented frame */
function watchFrames() {
  const video = getVideo();
  if (!video?.requestVideoFrameCallback) return;
  frameCallback = video.requestVideoFrameCallback((_, meta) => {
    frameTime = meta.mediaTime;
    watchFrames();
  });
}

function onScroll() {
  if (!strip.value || !duration.value) return;

  // Ignore scroll events caused by scrollToTime
  if (Math.abs(strip.value.scrollLeft - time.value * pxPerSec.value) < 1) return;

  time.value = utils.clamp(strip.value.scrollLeft / pxPerSec.value, 0, duration.value);
  seek(time.value);
}

/** Mouse wheels scroll the strip sideways */
function onWheel(e: WheelEvent) {
  strip.value?.scrollBy({ left: e.deltaX + e.deltaY });
}

/** Move to the middle of the adjacent frame */
function step(dir: number) {
  const frame = Math.floor(time.value * fps.value) + dir;
  time.value = utils.clamp((frame + 0.5) / fps.value, 0, duration.value);
  scrollToTime();
  seek(time.value);
}

function scrollToTime() {
  if (strip.value) strip.value.scrollLeft = time.value * pxPerSec.value;
}

/** Seek without queueing up more than one pending seek */
function seek(to: number) {
  pendingSeek = to;
  if (!seeking) flushSeek();
}

function flushSeek() {
  const to = pendingSeek;
  pendingSeek = null;
  if (to === null) return;
  seeking = true;
  seekTimer.set(onSeeked, SEEK_TIMEOUT_MS);
  props.player.currentTime = to;
}

function onSeeked() {
  seekTimer.clear();
  seeking = false;
  flushSeek();
}

function onDurationChange() {
  duration.value = props.player.duration || props.photo.video_duration || 0;
  void nextTick(scrollToTime);
}

/** Keep viewer and player shortcuts (e.g. delete) away while capturing */
function onKeydown(e: KeyboardEvent) {
  e.stopPropagation();
  if (e.key === 'ArrowLeft' || e.key === 'ArrowRight') {
    e.preventDefault();
    step(e.key === 'ArrowLeft' ? -1 : 1);
  } else if (e.key === 'Escape') {
    e.preventDefault();
    close();
  }
}

/** Keep the frame next to the video in the open album, if any */
async function addToAlbum(fileid: number): Promise<boolean> {
  const { user, name } = route.params;
  if (!routeIs.Albums || !user || !name) return true;

  let added = false;
  try {
    for await (const ids of dav.addToAlbum(String(user), String(name), [{ fileid } as IPhoto])) {
      added ||= ids.includes(fileid);
    }
  } catch (e) {
    console.error('FrameCapture: failed to add frame to album', e);
  }
  return added;
}

async function save() {
  if (saving.value) return;
  saving.value = true;

  // ffmpeg picks the first frame at or after the time, so aim just before the one on screen
  const at = frameTime !== null ? Math.max(frameTime - 0.001, 0) : time.value;

  try {
    const res = await axios.post<{ fileid: number; folder: string | null }>(API.VIDEO_FRAME(props.photo.fileid), {
      time: at,
    });
    const { fileid } = res.data;
    const folder = res.data.folder || '/';

    if (await addToAlbum(fileid)) {
      showSuccess(t('memories', 'Frame saved to {folder}', { folder }));
    } else {
      showError(t('memories', 'Frame saved to {folder}, but not added to the album', { folder }));
    }
    utils.bus.emit('files:file:created', { fileid });
  } catch (e: any) {
    showError(
      t('memories', 'Failed to save frame: {error}', {
        error: e?.response?.data?.message ?? e?.message ?? String(e),
      }),
    );
  } finally {
    saving.value = false;
  }
}
</script>

<style lang="scss" scoped>
.frame-capture {
  position: absolute;
  inset: 0;
  z-index: 100003;
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  pointer-events: auto;
  color: white;

  > .top,
  > .bottom {
    background: rgba(0, 0, 0, 0.75);
    padding: 8px 12px;
    padding-bottom: calc(8px + env(safe-area-inset-bottom, 0px));
  }

  > .top {
    display: flex;
    align-items: center;
    gap: 8px;
    padding-top: calc(8px + env(safe-area-inset-top, 0px));

    .title {
      flex: 1;
      font-weight: 600;
      font-size: 1.1em;
    }

    :deep(.button-vue--tertiary-no-background) {
      color: white;
    }
  }

  > .bottom {
    .time {
      text-align: center;
      font-variant-numeric: tabular-nums;
      margin-bottom: 6px;
    }

    .controls {
      display: flex;
      align-items: center;
      gap: 4px;

      :deep(.button-vue) {
        color: white;
      }
    }
  }

  .strip-outer {
    position: relative;
    flex: 1;
    min-width: 0;
  }

  .strip {
    display: flex; // track margins count towards the scroll width
    direction: ltr; // scrollLeft is the playback position
    overflow-x: auto;
    overflow-y: hidden;
    scrollbar-width: none;
    touch-action: pan-x;
    &::-webkit-scrollbar {
      display: none;
    }
  }

  .track {
    flex: none;
    position: relative;
    height: 48px; // STRIP_HEIGHT
    border-radius: 4px;
    overflow: hidden;
    background: rgba(255, 255, 255, 0.15);
  }

  .cue {
    position: absolute;
    top: 0;
    height: 100%;
    display: flex;
    overflow: hidden;
  }

  .thumb {
    flex-shrink: 0;
    height: 100%;
    overflow: hidden;
  }

  .sprite {
    transform-origin: 0 0;
  }

  .cursor {
    position: absolute;
    top: -4px;
    bottom: -4px;
    left: 50%;
    width: 3px;
    margin-left: -1.5px;
    border-radius: 2px;
    background: white;
    box-shadow: 0 0 4px rgba(0, 0, 0, 0.6);
    pointer-events: none;
  }
}
</style>
