<script setup>
import { computed, nextTick, ref } from 'vue';

const props = defineProps({
    connections: { type: Array, required: true },
});

const rows = ref([...props.connections]);
const draggedIndex = ref(null);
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

function startDrag(event, index) {
    draggedIndex.value = index;
    event.dataTransfer.setData('text/plain', rows.value[index].id);
    event.dataTransfer.effectAllowed = 'move';
}

function dropRow(index) {
    if (draggedIndex.value === null) return;

    moveRow(draggedIndex.value, index);
    draggedIndex.value = null;
}
</script>

<template>
    <p v-if="rows.length === 0" class="mb-0">У серверов пока нет подключений.</p>
    <template v-else>
        <p>Порядок строк используется в подписках Happ и V2Ray. Неактивные серверы пропускаются.</p>
        <input type="hidden" name="order" :value="order">
        <div class="table-responsive">
            <table class="table table-bordered align-middle">
                <thead>
                    <tr>
                        <th scope="col">Позиция</th>
                        <th scope="col">Сервер</th>
                        <th scope="col">Протокол и адрес</th>
                        <th scope="col">Статус сервера</th>
                        <th scope="col">Переместить</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="(row, index) in rows"
                        :key="row.id"
                        draggable="true"
                        @dragstart="startDrag($event, index)"
                        @dragover.prevent
                        @drop.prevent="dropRow(index)"
                        @dragend="draggedIndex = null"
                    >
                        <td>{{ index + 1 }}</td>
                        <td>{{ row.serverName }}</td>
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
