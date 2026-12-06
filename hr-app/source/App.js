import React, { useCallback, useEffect, useState } from 'react';
import { ActivityIndicator, AppState, Pressable, StyleSheet, Text, View } from 'react-native';
import { StatusBar } from 'expo-status-bar';
import { SafeAreaProvider, useSafeAreaInsets } from 'react-native-safe-area-context';
import { api, loadSession, saveToken, setUnauthorizedHandler } from './src/api';
import { DEFAULT_SERVER_URL } from './src/config';
import { onNotificationReceived, onNotificationTap, registerForPush } from './src/push';
import { colors } from './src/theme';
import LoginScreen from './src/screens/LoginScreen';
import AttendanceScreen from './src/screens/AttendanceScreen';
import RequestsScreen from './src/screens/RequestsScreen';
import PayslipScreen from './src/screens/PayslipScreen';
import NotificationsScreen from './src/screens/NotificationsScreen';
import ProfileScreen from './src/screens/ProfileScreen';

const TABS = [
  { key: 'attendance', label: 'Chấm công', icon: '🕒', title: 'Chấm công' },
  { key: 'requests', label: 'Đơn từ', icon: '📝', title: 'Đơn từ' },
  { key: 'payslip', label: 'Lương', icon: '💰', title: 'Phiếu lương' },
  { key: 'notifications', label: 'Thông báo', icon: '🔔', title: 'Thông báo' },
  { key: 'profile', label: 'Tôi', icon: '👤', title: 'Tài khoản' },
];

export default function App() {
  return (
    <SafeAreaProvider>
      <Root />
    </SafeAreaProvider>
  );
}

function Root() {
  const [booting, setBooting] = useState(true);
  const [serverUrl, setServerUrl] = useState('');
  const [user, setUser] = useState(null);

  const signOutLocal = useCallback(async () => {
    await saveToken('');
    setUser(null);
  }, []);

  useEffect(() => {
    setUnauthorizedHandler(() => {
      signOutLocal();
    });
    (async () => {
      try {
        const session = await loadSession();
        setServerUrl(session.serverUrl || DEFAULT_SERVER_URL);
        if (session.hasToken) {
          const me = await api('me.php');
          setUser(me.user);
        }
      } catch (e) {
        // Không tải được phiên cũ: hiển thị màn hình đăng nhập.
      } finally {
        setBooting(false);
      }
    })();
  }, [signOutLocal]);

  const logout = async () => {
    try {
      await api('logout.php', { method: 'POST' });
    } catch (e) {
      // Vẫn đăng xuất trên máy dù máy chủ không phản hồi.
    }
    await signOutLocal();
  };

  if (booting) {
    return (
      <View style={styles.center}>
        <ActivityIndicator size="large" color={colors.primary} />
      </View>
    );
  }

  if (!user) {
    return (
      <>
        <StatusBar style="light" />
        <LoginScreen
          initialServerUrl={serverUrl}
          onLoggedIn={async (u) => {
            const session = await loadSession();
            setServerUrl(session.serverUrl);
            setUser(u);
          }}
        />
      </>
    );
  }

  return <Main user={user} serverUrl={serverUrl} onLogout={logout} />;
}

function Main({ user, serverUrl, onLogout }) {
  const insets = useSafeAreaInsets();
  const [tab, setTab] = useState('attendance');
  const [unread, setUnread] = useState(0);
  const [pushStatus, setPushStatus] = useState('');
  const [notifKey, setNotifKey] = useState(0);

  const refreshUnread = useCallback(async () => {
    try {
      const me = await api('me.php');
      setUnread(me.unread_notifications);
    } catch (e) {
      // Bỏ qua: số thông báo chưa đọc sẽ cập nhật ở lần sau.
    }
  }, []);

  useEffect(() => {
    refreshUnread();
    registerForPush().then(setPushStatus);

    const offTap = onNotificationTap(() => {
      setTab('notifications');
      setNotifKey((k) => k + 1);
    });
    const offReceive = onNotificationReceived(() => {
      refreshUnread();
      setNotifKey((k) => k + 1);
    });
    const appSub = AppState.addEventListener('change', (state) => {
      if (state === 'active') refreshUnread();
    });
    return () => {
      offTap();
      offReceive();
      appSub.remove();
    };
  }, [refreshUnread]);

  const current = TABS.find((t) => t.key === tab);

  return (
    <View style={{ flex: 1, backgroundColor: colors.bg }}>
      <StatusBar style="light" />
      <View style={[styles.header, { paddingTop: insets.top + 10 }]}>
        <Text style={styles.headerTitle}>{current.title}</Text>
        <Text style={styles.headerUser} numberOfLines={1}>{user.full_name}</Text>
      </View>

      <View style={{ flex: 1 }}>
        {tab === 'attendance' ? <AttendanceScreen /> : null}
        {tab === 'requests' ? <RequestsScreen /> : null}
        {tab === 'payslip' ? <PayslipScreen user={user} /> : null}
        {tab === 'notifications' ? <NotificationsScreen refreshKey={notifKey} onUnreadChange={setUnread} /> : null}
        {tab === 'profile' ? <ProfileScreen user={user} serverUrl={serverUrl} pushStatus={pushStatus} onLogout={onLogout} /> : null}
      </View>

      <View style={[styles.tabBar, { paddingBottom: Math.max(insets.bottom, 8) }]}>
        {TABS.map((t) => {
          const active = t.key === tab;
          return (
            <Pressable key={t.key} style={styles.tabItem} onPress={() => setTab(t.key)}>
              <View>
                <Text style={[styles.tabIcon, !active && { opacity: 0.45 }]}>{t.icon}</Text>
                {t.key === 'notifications' && unread > 0 ? (
                  <View style={styles.dot}>
                    <Text style={styles.dotText}>{unread > 99 ? '99+' : String(unread)}</Text>
                  </View>
                ) : null}
              </View>
              <Text style={[styles.tabLabel, active && styles.tabLabelActive]}>{t.label}</Text>
            </Pressable>
          );
        })}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  center: { flex: 1, alignItems: 'center', justifyContent: 'center', backgroundColor: colors.bg },
  header: { backgroundColor: colors.primary, paddingHorizontal: 16, paddingBottom: 12, flexDirection: 'row', alignItems: 'flex-end', justifyContent: 'space-between' },
  headerTitle: { color: '#fff', fontSize: 20, fontWeight: '800' },
  headerUser: { color: '#dbeafe', fontSize: 13, maxWidth: '55%' },
  tabBar: { flexDirection: 'row', backgroundColor: colors.card, borderTopWidth: 1, borderTopColor: colors.border, paddingTop: 6 },
  tabItem: { flex: 1, alignItems: 'center' },
  tabIcon: { fontSize: 22 },
  tabLabel: { fontSize: 11, color: colors.muted, marginTop: 2, fontWeight: '600' },
  tabLabelActive: { color: colors.primary },
  dot: { position: 'absolute', top: -4, right: -14, minWidth: 18, height: 18, borderRadius: 9, backgroundColor: colors.danger, alignItems: 'center', justifyContent: 'center', paddingHorizontal: 4 },
  dotText: { color: '#fff', fontSize: 10, fontWeight: '800' },
});
