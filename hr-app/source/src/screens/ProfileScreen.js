import React, { useState } from 'react';
import { Alert, Modal, ScrollView, StyleSheet, Text, View } from 'react-native';
import { Button, Card, Row } from '../components';
import { colors } from '../theme';
import ApprovalsScreen from './ApprovalsScreen';

export default function ProfileScreen({ user, serverUrl, pushStatus, onLogout }) {
  const [approvalsOpen, setApprovalsOpen] = useState(false);

  const confirmLogout = () => {
    Alert.alert('Đăng xuất', 'Bạn muốn đăng xuất khỏi ứng dụng?', [
      { text: 'Hủy', style: 'cancel' },
      { text: 'Đăng xuất', style: 'destructive', onPress: onLogout },
    ]);
  };

  return (
    <ScrollView contentContainerStyle={{ padding: 16 }}>
      <Card style={{ alignItems: 'center' }}>
        <View style={styles.avatar}>
          <Text style={styles.avatarText}>{(user.full_name || 'U').trim().charAt(0).toUpperCase()}</Text>
        </View>
        <Text style={styles.name}>{user.full_name}</Text>
        <Text style={styles.role}>{user.role_name}</Text>
      </Card>

      <Card>
        <Row label="Mã nhân viên" value={user.employee_code} />
        <Row label="Tên đăng nhập" value={user.username} />
        <Row label="Phòng ban" value={user.department_name || '—'} />
        <Row label="Thông báo đẩy" value={pushStatus || 'Đang kiểm tra…'} />
        <Row label="Máy chủ" value={serverUrl} />
      </Card>

      {user.is_approver ? (
        <Button title="Duyệt đơn nghỉ phép / tăng ca" onPress={() => setApprovalsOpen(true)} style={{ marginBottom: 12 }} />
      ) : null}
      <Button title="Đăng xuất" variant="outline" onPress={confirmLogout} />

      <Modal visible={approvalsOpen} animationType="slide" onRequestClose={() => setApprovalsOpen(false)}>
        <ApprovalsScreen onClose={() => setApprovalsOpen(false)} />
      </Modal>
    </ScrollView>
  );
}

const styles = StyleSheet.create({
  avatar: { width: 72, height: 72, borderRadius: 36, backgroundColor: colors.primary, alignItems: 'center', justifyContent: 'center', marginBottom: 8 },
  avatarText: { color: '#fff', fontSize: 30, fontWeight: '800' },
  name: { fontSize: 18, fontWeight: '800', color: colors.text },
  role: { fontSize: 14, color: colors.muted, marginTop: 2 },
});
