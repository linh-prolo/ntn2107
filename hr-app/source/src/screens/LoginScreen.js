import React, { useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, Text, View } from 'react-native';
import * as Device from 'expo-device';
import { api, normalizeServerUrl, saveServerUrl, saveToken } from '../api';
import { Button, Card, Field, Notice } from '../components';
import { colors } from '../theme';

export default function LoginScreen({ initialServerUrl, onLoggedIn }) {
  const [server, setServer] = useState(initialServerUrl || '');
  const [username, setUsername] = useState('');
  const [password, setPassword] = useState('');
  const [error, setError] = useState('');
  const [busy, setBusy] = useState(false);

  const submit = async () => {
    setError('');
    const url = normalizeServerUrl(server);
    if (!url) return setError('Vui lòng nhập địa chỉ máy chủ.');
    if (!username.trim() || !password) return setError('Vui lòng nhập tên đăng nhập và mật khẩu.');

    setBusy(true);
    try {
      await saveServerUrl(url);
      const data = await api('login.php', {
        method: 'POST',
        body: {
          username: username.trim(),
          password,
          platform: Platform.OS,
          device_name: Device.modelName || Platform.OS,
        },
      });
      await saveToken(data.token);
      onLoggedIn(data.user);
    } catch (e) {
      setError(e.message);
    } finally {
      setBusy(false);
    }
  };

  return (
    <KeyboardAvoidingView style={{ flex: 1, backgroundColor: colors.primary }} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
      <ScrollView contentContainerStyle={styles.wrap} keyboardShouldPersistTaps="handled">
        <Text style={styles.brand}>NTN Nhân sự</Text>
        <Text style={styles.tagline}>Chấm công · Đơn từ · Phiếu lương</Text>
        <Card style={{ padding: 20 }}>
          <Notice text={error} />
          <Field
            label="Địa chỉ máy chủ"
            value={server}
            onChangeText={setServer}
            placeholder="vd: 192.168.1.10:8080/erp"
            autoCapitalize="none"
            autoCorrect={false}
            keyboardType="url"
          />
          <Field
            label="Tên đăng nhập hoặc mã nhân viên"
            value={username}
            onChangeText={setUsername}
            autoCapitalize="none"
            autoCorrect={false}
          />
          <Field label="Mật khẩu" value={password} onChangeText={setPassword} secureTextEntry onSubmitEditing={submit} />
          <Button title="Đăng nhập" onPress={submit} loading={busy} />
        </Card>
        <View style={{ height: 40 }} />
      </ScrollView>
    </KeyboardAvoidingView>
  );
}

const styles = StyleSheet.create({
  wrap: { flexGrow: 1, justifyContent: 'center', padding: 20 },
  brand: { color: '#fff', fontSize: 30, fontWeight: '800', textAlign: 'center' },
  tagline: { color: '#dbeafe', fontSize: 14, textAlign: 'center', marginTop: 6, marginBottom: 24 },
});
