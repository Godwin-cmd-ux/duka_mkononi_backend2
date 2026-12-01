import { Ionicons } from '@expo/vector-icons';
import AsyncStorage from '@react-native-async-storage/async-storage';
import { useRouter } from 'expo-router';
import React, { useCallback, useEffect, useMemo, useState } from 'react';
import {
  ActivityIndicator,
  Alert,
  Clipboard,
  RefreshControl,
  ScrollView,
  Share,
  StyleSheet,
  Text,
  TouchableOpacity,
  View,
} from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';
import { useLang } from '../../context/LanguageContext';
import { fetchWithTimeout, requireNetwork } from '../../lib/network';
import { useTheme, ThemeColors } from '../../lib/theme';
import { API_BASE_URL } from '../../constants/api';

/**
 * Alika Muuzaji — the admin's invitation screen.
 *
 * The server (POST /api/admin/invitations) derives the business from the JWT
 * and only asks for a branch when the business is branch-based, so this screen
 * stays usable for every business: a business without branches generates
 * business-wide codes and the branch picker is simply not rendered.
 *
 * A code is turned into a shareable signup link
 * (https://dukamkononi.com/cashier-signup?code=DMXXXXXXXX) so the admin can
 * send it through WhatsApp/SMS instead of dictating the code.
 */

const SIGNUP_URL = 'https://dukamkononi.com/cashier-signup';
const EXPIRY_OPTIONS = [7, 30, 60, 90];

type Branch = { id: string; branch_name: string; status?: string };

type Invitation = {
  id: string;
  code: string;
  branch_id?: string | null;
  branch_name?: string | null;
  status: string;
  expires_at?: string | null;
  used_at?: string | null;
  created_at?: string | null;
};

const JSON_HEADERS = {
  Accept: 'application/json',
  'Content-Type': 'application/json',
  'ngrok-skip-browser-warning': 'true',
};

const invitationLink = (code: string) => `${SIGNUP_URL}?code=${encodeURIComponent(code)}`;

export default function AlikaMuuzajiScreen() {
  const router = useRouter();
  const { t } = useLang();
  const { colors } = useTheme();
  const styles = useMemo(() => createStyles(colors), [colors]);

  const [loading, setLoading] = useState(true);
  const [refreshing, setRefreshing] = useState(false);
  const [generating, setGenerating] = useState(false);
  const [revokingId, setRevokingId] = useState<string | null>(null);
  const [error, setError] = useState('');

  const [businessName, setBusinessName] = useState('');
  const [structure, setStructure] = useState('non_branch');
  const [branches, setBranches] = useState<Branch[]>([]);
  const [branchId, setBranchId] = useState('');

  const [expiryDays, setExpiryDays] = useState(30);
  const [invitations, setInvitations] = useState<Invitation[]>([]);
  const [generated, setGenerated] = useState<Invitation | null>(null);
  const [copiedCode, setCopiedCode] = useState<string | null>(null);

  const L = useCallback(
    (key: string, fallback: string) => {
      const translated = t(key);
      return translated === key ? fallback : translated;
    },
    [t]
  );

  const signOut = useCallback(async () => {
    Alert.alert(
      L('msimamizi_alika.session_title', 'Kikao kimeisha'),
      L('msimamizi_alika.session_message', 'Tafadhali ingia tena kuendelea.')
    );
    router.replace('/login?role=msimamizi' as any);
  }, [L, router]);

  const handleResponse = useCallback(
    async (response: Response) => {
      const body = await response.json().catch(() => ({}));

      if (response.status === 401) {
        await signOut();
        return { ok: false, body };
      }

      if (!response.ok) {
        throw new Error(
          body?.error || L('msimamizi_alika.error_general', 'Imeshindikana kukamilisha ombi.')
        );
      }

      return { ok: true, body };
    },
    [L, signOut]
  );

  // Business + branches. Same endpoint the dashboard and settings already use,
  // so the structure here always matches what the server will enforce.
  const loadBusiness = useCallback(async () => {
    const token = await AsyncStorage.getItem('userToken');
    if (!token) {
      await signOut();
      return;
    }

    const response = await fetchWithTimeout(`${API_BASE_URL}/api/branches`, {
      method: 'GET',
      headers: { ...JSON_HEADERS, Authorization: `Bearer ${token}` },
    });
    const result = await handleResponse(response);
    if (!result.ok) return;

    const business = result.body?.business || {};
    const list: Branch[] = Array.isArray(result.body?.branches) ? result.body.branches : [];
    const active = list.filter((branch) => (branch.status || 'active') !== 'inactive');

    setBusinessName(business.business_name || '');
    setStructure(business.business_structure === 'branch' ? 'branch' : 'non_branch');
    setBranches(active);
    setBranchId((current) => current || (active.length === 1 ? String(active[0].id) : ''));
  }, [handleResponse, signOut]);

  const loadInvitations = useCallback(async () => {
    const token = await AsyncStorage.getItem('userToken');
    if (!token) {
      await signOut();
      return;
    }

    const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/invitations`, {
      method: 'GET',
      headers: { ...JSON_HEADERS, Authorization: `Bearer ${token}` },
    });
    const result = await handleResponse(response);
    if (!result.ok) return;

    setInvitations(Array.isArray(result.body?.invitations) ? result.body.invitations : []);
  }, [handleResponse, signOut]);

  const load = useCallback(async () => {
    if (!(await requireNetwork())) {
      setError(L('msimamizi_alika.error_network', 'Hakuna mtandao. Angalia muunganisho wako.'));
      setLoading(false);
      return;
    }

    setError('');
    try {
      await Promise.all([loadBusiness(), loadInvitations()]);
    } catch (err: any) {
      setError(err?.message || L('msimamizi_alika.error_general', 'Imeshindikana kupakia taarifa.'));
    } finally {
      setLoading(false);
      setRefreshing(false);
    }
  }, [L, loadBusiness, loadInvitations]);

  useEffect(() => {
    load();
  }, [load]);

  const generate = async () => {
    if (generating) return;

    if (structure === 'branch' && !branchId) {
      Alert.alert(
        L('msimamizi_alika.error_title', 'Hitilafu'),
        L('msimamizi_alika.branch_required', 'Chagua tawi ambalo mwaliko utatumika.')
      );
      return;
    }

    if (!(await requireNetwork())) return;

    setGenerating(true);
    setGenerated(null);
    try {
      const token = await AsyncStorage.getItem('userToken');
      if (!token) {
        await signOut();
        return;
      }

      const response = await fetchWithTimeout(`${API_BASE_URL}/api/admin/invitations`, {
        method: 'POST',
        headers: { ...JSON_HEADERS, Authorization: `Bearer ${token}` },
        body: JSON.stringify({
          branch_id: structure === 'branch' ? branchId : null,
          expires_in_days: expiryDays,
        }),
      });
      const result = await handleResponse(response);
      if (!result.ok) return;

      const invitation: Invitation = result.body?.invitation;
      setGenerated(invitation);
      setInvitations((prev) => [invitation, ...prev.filter((item) => item.id !== invitation.id)]);
    } catch (err: any) {
      Alert.alert(
        L('msimamizi_alika.error_title', 'Hitilafu'),
        err?.message || L('msimamizi_alika.error_create', 'Imeshindikana kuunda msimbo wa mwaliko.')
      );
    } finally {
      setGenerating(false);
    }
  };

  // React Native's Clipboard still ships inside the app's native runtime, so a
  // copy button can be delivered over the air without a new build (unlike
  // expo-clipboard, which would need a native rebuild first).
  const copyCode = async (code: string) => {
    try {
      Clipboard.setString(code);
      setCopiedCode(code);
      setTimeout(() => setCopiedCode((current) => (current === code ? null : current)), 2000);
    } catch {
      await Share.share({ message: code });
    }
  };

  const share = async (invitation: Invitation) => {
    const link = invitationLink(invitation.code);
    try {
      await Share.share({
        message: L(
          'msimamizi_alika.share_message',
          'Karibu {business}! Jiunge kama muuzaji kwa kutumia kiungo hiki: {link}\nMsimbo: {code}'
        )
          .replace('{business}', businessName || 'Duka Mkononi')
          .replace('{link}', link)
          .replace('{code}', invitation.code),
        url: link,
        title: L('msimamizi_alika.title', 'Alika Muuzaji'),
      });
    } catch {
      // The user dismissed the share sheet — nothing to report.
    }
  };

  const revoke = (invitation: Invitation) => {
    Alert.alert(
      L('msimamizi_alika.revoke_title', 'Ghairi mwaliko'),
      L('msimamizi_alika.revoke_message', 'Msimbo huu hautatumika tena. Endelea?'),
      [
        { text: L('msimamizi_alika.cancel', 'Ghairi'), style: 'cancel' },
        {
          text: L('msimamizi_alika.revoke', 'Ghairi msimbo'),
          style: 'destructive',
          onPress: async () => {
            setRevokingId(invitation.id);
            try {
              const token = await AsyncStorage.getItem('userToken');
              if (!token) {
                await signOut();
                return;
              }

              const response = await fetchWithTimeout(
                `${API_BASE_URL}/api/admin/invitations/${encodeURIComponent(invitation.id)}/revoke`,
                { method: 'POST', headers: { ...JSON_HEADERS, Authorization: `Bearer ${token}` } }
              );
              const result = await handleResponse(response);
              if (!result.ok) return;

              setInvitations((prev) =>
                prev.map((item) =>
                  item.id === invitation.id ? { ...item, status: 'revoked' } : item
                )
              );
              setGenerated((prev) =>
                prev && prev.id === invitation.id ? { ...prev, status: 'revoked' } : prev
              );
            } catch (err: any) {
              Alert.alert(
                L('msimamizi_alika.error_title', 'Hitilafu'),
                err?.message || L('msimamizi_alika.error_revoke', 'Imeshindikana kughairi mwaliko.')
              );
            } finally {
              setRevokingId(null);
            }
          },
        },
      ]
    );
  };

  const statusLabel = (status: string) => {
    if (status === 'used') return L('msimamizi_alika.status_used', 'Imetumika');
    if (status === 'revoked') return L('msimamizi_alika.status_revoked', 'Imeghairiwa');
    if (status === 'expired') return L('msimamizi_alika.status_expired', 'Muda umeisha');
    return L('msimamizi_alika.status_active', 'Inatumika');
  };

  const statusColor = (status: string) => {
    if (status === 'used') return colors.muted;
    if (status === 'revoked' || status === 'expired') return colors.danger;
    return colors.success;
  };

  const formatDate = (value?: string | null) => {
    if (!value) return '—';
    const date = new Date(value);
    return Number.isNaN(date.getTime()) ? '—' : date.toLocaleDateString();
  };

  return (
    <SafeAreaView style={styles.page} edges={['top', 'bottom']}>
      <View style={styles.topBar}>
        <TouchableOpacity
          onPress={() => router.back()}
          style={styles.backButton}
          accessibilityRole="button"
          accessibilityLabel={L('msimamizi_alika.back', 'Rudi')}
        >
          <Ionicons name="arrow-back" size={22} color={colors.ink} />
        </TouchableOpacity>
        <Text style={styles.topTitle}>{L('msimamizi_alika.title', 'Alika Muuzaji')}</Text>
        <View style={styles.backButton} />
      </View>

      <ScrollView
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={refreshing}
            onRefresh={() => {
              setRefreshing(true);
              load();
            }}
            tintColor={colors.primary}
          />
        }
      >
        {loading ? (
          <View style={styles.center}>
            <ActivityIndicator size="large" color={colors.primary} />
            <Text style={styles.muted}>{L('msimamizi_alika.loading', 'Inapakia...')}</Text>
          </View>
        ) : (
          <>
            {error ? (
              <View style={styles.errorBanner}>
                <Ionicons name="alert-circle" size={16} color={colors.danger} />
                <Text style={styles.errorText}>{error}</Text>
              </View>
            ) : null}

            <View style={styles.card}>
              <Text style={styles.cardLabel}>{L('msimamizi_alika.business', 'Biashara')}</Text>
              <Text style={styles.businessName}>{businessName || '—'}</Text>
              <Text style={styles.hint}>
                {structure === 'branch'
                  ? L(
                      'msimamizi_alika.branch_hint',
                      'Biashara hii ina matawi. Chagua tawi ambalo muuzaji ataunganishwa nalo.'
                    )
                  : L(
                      'msimamizi_alika.non_branch_hint',
                      'Biashara hii haina matawi. Mwaliko utatumika kwa biashara yote.'
                    )}
              </Text>
            </View>

            {/* The picker only exists for branch businesses; a business
                without branches never sees an empty, unusable dropdown. */}
            {structure === 'branch' ? (
              <View style={styles.card}>
                <Text style={styles.cardLabel}>{L('msimamizi_alika.branch', 'Tawi')}</Text>
                {branches.length === 0 ? (
                  <Text style={styles.warnText}>
                    {L(
                      'msimamizi_alika.no_branches',
                      'Hakuna tawi lililowekwa bado. Ongeza tawi kwenye mipangilio kwanza.'
                    )}
                  </Text>
                ) : (
                  <View style={styles.chips}>
                    {branches.map((branch) => {
                      const active = String(branch.id) === String(branchId);
                      return (
                        <TouchableOpacity
                          key={String(branch.id)}
                          onPress={() => setBranchId(String(branch.id))}
                          style={[styles.chip, active && styles.chipActive]}
                        >
                          <Text style={[styles.chipText, active && styles.chipTextActive]}>
                            {branch.branch_name}
                          </Text>
                        </TouchableOpacity>
                      );
                    })}
                  </View>
                )}
              </View>
            ) : null}

            <View style={styles.card}>
              <Text style={styles.cardLabel}>{L('msimamizi_alika.expiry', 'Muda wa Mwaliko')}</Text>
              <View style={styles.chips}>
                {EXPIRY_OPTIONS.map((days) => {
                  const active = days === expiryDays;
                  return (
                    <TouchableOpacity
                      key={days}
                      onPress={() => setExpiryDays(days)}
                      style={[styles.chip, active && styles.chipActive]}
                    >
                      <Text style={[styles.chipText, active && styles.chipTextActive]}>
                        {L('msimamizi_alika.days', 'Siku {count}').replace('{count}', String(days))}
                      </Text>
                    </TouchableOpacity>
                  );
                })}
              </View>
            </View>

            <TouchableOpacity
              onPress={generate}
              disabled={generating || (structure === 'branch' && branches.length === 0)}
              style={[
                styles.primaryButton,
                (generating || (structure === 'branch' && branches.length === 0)) &&
                  styles.primaryButtonDisabled,
              ]}
            >
              {generating ? (
                <ActivityIndicator color="#fff" />
              ) : (
                <>
                  <Ionicons name="person-add" size={18} color="#fff" />
                  <Text style={styles.primaryButtonText}>
                    {L('msimamizi_alika.generate', 'Zindua Kiungo cha Mwaliko')}
                  </Text>
                </>
              )}
            </TouchableOpacity>

            {generated ? (
              <View style={styles.resultCard}>
                <Text style={styles.resultLabel}>
                  {L('msimamizi_alika.generated', 'Msimbo wa Mwaliko')}
                </Text>
                <Text style={styles.code}>{generated.code}</Text>
                <Text style={styles.link} selectable>
                  {invitationLink(generated.code)}
                </Text>
                <View style={styles.resultActions}>
                  <TouchableOpacity
                    onPress={() => copyCode(generated.code)}
                    style={styles.copyButton}
                    accessibilityRole="button"
                    accessibilityLabel={L('msimamizi_alika.copy_code', 'Nakili Msimbo')}
                  >
                    <Ionicons
                      name={copiedCode === generated.code ? 'checkmark-circle' : 'copy-outline'}
                      size={16}
                      color={colors.ink}
                    />
                    <Text style={styles.copyButtonText}>
                      {copiedCode === generated.code
                        ? L('msimamizi_alika.code_copied', 'Msimbo umenakiliwa')
                        : L('msimamizi_alika.copy_code', 'Nakili Msimbo')}
                    </Text>
                  </TouchableOpacity>
                  <TouchableOpacity onPress={() => share(generated)} style={styles.shareButton}>
                    <Ionicons name="share-social" size={16} color="#1e8449" />
                    <Text style={styles.shareButtonText}>
                      {L('msimamizi_alika.share', 'Tuma / Nakili Kiungo')}
                    </Text>
                  </TouchableOpacity>
                </View>
                {generated.status !== 'active' ? (
                  <Text style={styles.warnText}>{statusLabel(generated.status)}</Text>
                ) : null}
              </View>
            ) : null}

            <View style={styles.card}>
              <Text style={styles.cardLabel}>
                {L('msimamizi_alika.recent', 'Mialiko ya Hivi Karibuni')}
              </Text>
              {invitations.length === 0 ? (
                <Text style={styles.muted}>
                  {L('msimamizi_alika.none', 'Hakuna mialiko bado.')}
                </Text>
              ) : (
                invitations.map((invitation) => (
                  <View key={String(invitation.id)} style={styles.invitationRow}>
                    <View style={{ flex: 1 }}>
                      <Text style={styles.invitationCode}>{invitation.code}</Text>
                      <Text style={styles.invitationMeta}>
                        {invitation.branch_name || L('msimamizi_alika.all_branches', 'Biashara yote')}
                        {' · '}
                        {L('msimamizi_alika.expires', 'Mwisho')}: {formatDate(invitation.expires_at)}
                      </Text>
                      <Text style={[styles.statusText, { color: statusColor(invitation.status) }]}>
                        {statusLabel(invitation.status)}
                      </Text>
                    </View>
                    <View style={styles.rowActions}>
                      <TouchableOpacity
                        onPress={() => copyCode(invitation.code)}
                        style={styles.iconButton}
                        accessibilityLabel={L('msimamizi_alika.copy_code', 'Nakili Msimbo')}
                      >
                        <Ionicons
                          name={
                            copiedCode === invitation.code
                              ? 'checkmark-circle-outline'
                              : 'copy-outline'
                          }
                          size={18}
                          color={copiedCode === invitation.code ? colors.success : colors.primary}
                        />
                      </TouchableOpacity>
                      <TouchableOpacity
                        onPress={() => share(invitation)}
                        style={styles.iconButton}
                        accessibilityLabel={L('msimamizi_alika.share', 'Tuma / Nakili Kiungo')}
                      >
                        <Ionicons name="share-social-outline" size={18} color={colors.primary} />
                      </TouchableOpacity>
                      {invitation.status === 'active' ? (
                        <TouchableOpacity
                          onPress={() => revoke(invitation)}
                          disabled={revokingId === invitation.id}
                          style={styles.iconButton}
                          accessibilityLabel={L('msimamizi_alika.revoke', 'Ghairi msimbo')}
                        >
                          {revokingId === invitation.id ? (
                            <ActivityIndicator size="small" color={colors.danger} />
                          ) : (
                            <Ionicons name="close-circle-outline" size={18} color={colors.danger} />
                          )}
                        </TouchableOpacity>
                      ) : null}
                    </View>
                  </View>
                ))
              )}
            </View>
          </>
        )}
      </ScrollView>
    </SafeAreaView>
  );
}

const createStyles = (colors: ThemeColors) =>
  StyleSheet.create({
    page: { flex: 1, backgroundColor: colors.page },
    topBar: {
      flexDirection: 'row',
      alignItems: 'center',
      justifyContent: 'space-between',
      paddingHorizontal: 12,
      paddingVertical: 10,
      borderBottomWidth: 1,
      borderBottomColor: colors.line,
      backgroundColor: colors.card,
    },
    backButton: {
      width: 38,
      height: 38,
      alignItems: 'center',
      justifyContent: 'center',
      borderRadius: 19,
    },
    topTitle: { fontSize: 17, fontWeight: '800', color: colors.ink },
    content: { padding: 16, paddingBottom: 40, gap: 12 },
    center: { alignItems: 'center', paddingVertical: 60, gap: 10 },
    card: {
      backgroundColor: colors.card,
      borderRadius: 14,
      padding: 14,
      borderWidth: 1,
      borderColor: colors.line,
    },
    cardLabel: {
      fontSize: 12,
      fontWeight: '700',
      color: colors.muted,
      textTransform: 'uppercase',
      letterSpacing: 0.6,
      marginBottom: 8,
    },
    businessName: { fontSize: 16, fontWeight: '800', color: colors.ink },
    hint: { fontSize: 12.5, color: colors.muted, lineHeight: 18, marginTop: 6 },
    warnText: { fontSize: 12.5, color: colors.warn, lineHeight: 18 },
    muted: { fontSize: 13, color: colors.muted, textAlign: 'center' },
    errorBanner: {
      flexDirection: 'row',
      alignItems: 'center',
      gap: 8,
      backgroundColor: colors.soft,
      borderRadius: 12,
      padding: 12,
    },
    errorText: { flex: 1, fontSize: 12.5, color: colors.danger },
    chips: { flexDirection: 'row', flexWrap: 'wrap', gap: 8 },
    chip: {
      paddingHorizontal: 14,
      paddingVertical: 9,
      borderRadius: 20,
      borderWidth: 1,
      borderColor: colors.line2,
      backgroundColor: colors.soft,
    },
    chipActive: { backgroundColor: colors.primary, borderColor: colors.primary },
    chipText: { fontSize: 13, fontWeight: '600', color: colors.ink },
    chipTextActive: { color: '#ffffff' },
    primaryButton: {
      flexDirection: 'row',
      alignItems: 'center',
      justifyContent: 'center',
      gap: 8,
      backgroundColor: colors.success,
      borderRadius: 14,
      paddingVertical: 15,
    },
    primaryButtonDisabled: { opacity: 0.5 },
    primaryButtonText: { color: '#ffffff', fontSize: 15, fontWeight: '800' },
    resultCard: {
      backgroundColor: colors.soft,
      borderRadius: 14,
      padding: 16,
      borderWidth: 1,
      borderColor: colors.success,
      gap: 8,
    },
    resultLabel: { fontSize: 12, fontWeight: '700', color: colors.success },
    code: {
      fontSize: 26,
      fontWeight: '900',
      letterSpacing: 2,
      color: colors.ink,
    },
    link: { fontSize: 12, color: colors.muted, lineHeight: 17 },
    resultActions: { flexDirection: 'row', gap: 8, marginTop: 6 },
    copyButton: {
      flex: 1,
      flexDirection: 'row',
      alignItems: 'center',
      justifyContent: 'center',
      gap: 7,
      backgroundColor: colors.card,
      borderWidth: 1,
      borderColor: colors.line2,
      borderRadius: 12,
      paddingVertical: 11,
    },
    copyButtonText: { fontSize: 13.5, fontWeight: '800', color: colors.ink },
    shareButton: {
      flex: 1,
      flexDirection: 'row',
      alignItems: 'center',
      justifyContent: 'center',
      gap: 7,
      backgroundColor: '#eafaf0',
      borderWidth: 1,
      borderColor: '#b7e4c8',
      borderRadius: 12,
      paddingVertical: 11,
    },
    shareButtonText: { fontSize: 13.5, fontWeight: '800', color: '#1e8449' },
    invitationRow: {
      flexDirection: 'row',
      alignItems: 'center',
      gap: 10,
      paddingVertical: 10,
      borderTopWidth: 1,
      borderTopColor: colors.line,
    },
    invitationCode: { fontSize: 15, fontWeight: '800', color: colors.ink, letterSpacing: 1 },
    invitationMeta: { fontSize: 11.5, color: colors.muted, marginTop: 2 },
    statusText: { fontSize: 11.5, fontWeight: '700', marginTop: 3 },
    rowActions: { flexDirection: 'row', alignItems: 'center', gap: 4 },
    iconButton: { padding: 8 },
  });
