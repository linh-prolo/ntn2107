import React, { useCallback, useEffect, useState } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, Text, View } from 'react-native';
import { api } from '../api';
import { Button, Empty, Loading, Notice } from '../components';
import { fmtDateTimeShort } from '../format';
import { colors } from '../theme';

export default function NotificationsScreen({ refreshKey, onUnreadChange }) {
  const [items, setItems] = useState(null);
  const [unread, setUnread] = useState(0);
  const [error, setError] = useState('');
  const [refreshing, setRefreshing] = useState(false);

  const load = useCallback(async () => {
    setError('');
    try {
      const data = await api('notifications.php');
      setItems(data.items);
      setUnread(data.unread);
      onUnreadChange(data.unread);
    } catch (e) {
      setError(e.message);
    } finally {
      setRefreshing(false);
    }
  }, [onUnreadChange]);

  useEffect(() => {
    load();
  }, [load, refreshKey]);

  const markRead = async (n) => {
    if (n.is_read) return;
    setItems((list) => list.map((x) => (x.id === n.id ? { ...x, is_read: true } : x)));
    const left = Math.max(0, unread - 1);
    setUnread(left);
    onUnreadChange(left);
    try {
      await api('notifications.php', { method: 'POST', body: { id: n.id } });
    } catch (e) {
      // Lần tải sau sẽ đồng bộ lại trạng thái.
    }
  };

  const markAll = async () => {
    try {
      await api('notifications.php', { method: 'POST', body: {} });
      await load();
    } catch (e) {
      setError(e.message);
    }
  };

  return (
    <ScrollView
      contentContainerStyle={{ padding: 16 }}
      refreshControl={<RefreshControl refreshing={refreshing} onRefresh={() => { setRefreshing(true); load(); }} />}
    >
      <Notice text={error} />
      {unread > 0 ? (
        <Button title={'Đánh dấu đã đọc tất cả (' + unread + ')'} variant="outline" onPress={markAll} style={{ marginBottom: 12 }} />
      ) : null}
      {!items && !error ? <Loading /> : null}
      {items && items.length === 0 ? <Empty text="Chưa có thông báo." /> : null}
      {items && items.map((n) => (
        <Pressable key={n.id} onPress={() => markRead(n)} style={[styles.item, !n.is_read && styles.itemUnread]}>
          <View style={styles.head}>
            <Text style={[styles.title, !n.is_read && { color: colors.primaryDark }]} numberOfLines={2}>{n.title}</Text>
            <Text style={styles.time}>{fmtDateTimeShort(n.created_at)}</Text>
          </View>
          <Text style={styles.msg}>{n.message}</Text>
        </Pressable>
      ))}
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  item: { backgroundColor: colors.card, borderRadius: 12, padding: 14, marginBottom: 10 },
  itemUnread: { borderLeftWidth: 4, borderLeftColor: colors.primary, backgroundColor: '#eff6ff' },
  head: { flexDirection: 'row', justifyContent: 'space-between', marginBottom: 4 },
  title: { flex: 1, fontSize: 15, fontWeight: '700', color: colors.text, paddingRight: 8 },
  time: { fontSize: 12, color: colors.muted },
  msg: { fontSize: 14, color: colors.text, lineHeight: 20 },
});
