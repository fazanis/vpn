<script setup>
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';

const props = defineProps({
    connections: { type: Array, required: true },
});

const rows = ref([...props.connections]);
const tableBody = ref(null);
const dragAvailable = ref(false);
let sortable;
const order = computed(() => JSON.stringify(rows.value.map(row => row.id)));

function moveRow(from, to) {
    if (to < 0 || to >= rows.value.length || from === to) return;

    const [row] = rows.value.splice(from, 1);
    rows.value.splice(to, 0, row);
}

async function moveWithButton(event, from, to) {
    const button = event.currentTarget;
    const controls = button.parentElement;

    moveRow(from, to);
    await nextTick();
    (button.disabled ? controls.querySelector('button:not(:disabled)') : button)?.focus();
}

onMounted(() => {
    if (!tableBody.value || rows.value.length < 2 || !window.Sortable) return;

    sortable = window.Sortable.create(tableBody.value, {
        handle: '.connection-drag-handle',
        draggable: 'tr',
        animation: 150,
        forceFallback: true,
        fallbackTolerance: 4,
        ghostClass: 'connection-drag-placeholder',
        onEnd({ item, from, oldIndex, newIndex }) {
            if (oldIndex == null || newIndex == null || oldIndex === newIndex) return;

            // Restore the DOM order before Vue reconciles its keyed rows.
            item.remove();
            from.insertBefore(item, from.children[oldIndex] ?? null);
            moveRow(oldIndex, newIndex);
        },
    });
    dragAvailable.value = true;
});

onBeforeUnmount(() => sortable?.destroy());
</script>

<template>
    <p v-if="rows.length === 0" class="mb-0">У серверов пока нет подключений.</p>
    <template v-else>
        <p v-if="dragAvailable">Перетащите строки за значок рядом с номером и сохраните порядок для Happ и V2Ray.</p>
        <input type="hidden" name="order" :value="order">
        <div class="table-responsive">
            <table class="table table-bordered align-middle">
                <thead>
                    <tr>
                        <th scope="col">Позиция</th>
                        <th scope="col">Сервер и подключение</th>
                        <th scope="col">Протокол и адрес</th>
                        <th scope="col">Статус сервера</th>
                        <th scope="col">Переместить</th>
                    </tr>
                </thead>
                <tbody ref="tableBody">
                    <tr v-for="(row, index) in rows" :key="row.id">
                        <td class="text-nowrap">
                            <span
                                v-if="dragAvailable"
                                class="connection-drag-handle"
                                title="Перетащить подключение"
                                aria-hidden="true"
                            ><i class="bi bi-grip-vertical"></i></span>
                            {{ index + 1 }}
                        </td>
                        <td>
                            {{ row.serverName }}
                            <div v-if="row.panelInboundId" class="small text-body-secondary">
                                {{ row.name || 'Входящее подключение' }} · #{{ row.panelInboundId }}
                            </div>
                        </td>
                        <td>{{ row.protocol }} {{ row.transport }} {{ row.address }}</td>
                        <td>{{ row.active ? 'Активен' : 'Неактивен' }}</td>
                        <td class="text-nowrap">
                            <button
                                type="button"
                                class="btn btn-outline-secondary btn-sm"
                                aria-label="Переместить выше"
                                :disabled="index === 0"
                                @click="moveWithButton($event, index, index - 1)"
                            >↑</button>
                            <button
                                type="button"
                                class="btn btn-outline-secondary btn-sm"
                                aria-label="Переместить ниже"
                                :disabled="index === rows.length - 1"
                                @click="moveWithButton($event, index, index + 1)"
                            >↓</button>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <button class="btn btn-primary" type="submit">Сохранить порядок</button>
    </template>
</template>

<style scoped>
.connection-drag-handle {
    display: inline-flex;
    width: 44px;
    height: 44px;
    align-items: center;
    justify-content: center;
    cursor: grab;
    touch-action: none;
    user-select: none;
}

.connection-drag-handle:active {
    cursor: grabbing;
}

.connection-drag-placeholder {
    opacity: 0.4;
}
</style>
