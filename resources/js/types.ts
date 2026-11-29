export type AcceptInvitationLinks = {
accept: string | null,
login: string | null,
register: string | null,
logout: string | null,
continue: string | null,
switchAccount: string | null,
cancel: string | null,
};
export type AcceptInvitationMetadata = {
links: AcceptInvitationLinks,
appName: string | null,
};
export type AcceptInvitationPageProps = {
state: 'ready' | 'sign_in_required' | 'register_required' | 'wrong_account' | 'unverified' | 'expired' | 'revoked' | 'invalid' | 'accepted' | 'already_member' | 'suspended' | 'authority_lapsed' | 'workspace_unavailable' | 'grants_changed',
workspace: WorkspaceSummary | null,
email: string | null,
roles: RoleBadge[],
metadata: AcceptInvitationMetadata,
signedInAs: string | null,
otherEmail: boolean,
};
export type CursorPaginatedDataCollection<TKey, TValue> = CursorPaginator<TKey, TValue>;
export type CursorPaginator<TKey, TValue> = {
data: TKey extends string ? Record<TKey, TValue> : TValue[],
links: {
url: string | null,
label: string,
active: boolean,
}[],
meta: {
path: string,
per_page: number,
next_cursor: string | null,
next_page_url: string | null,
prev_cursor: string | null,
prev_page_url: string | null,
},
};
export type CursorPaginatorInterface<TKey, TValue> = CursorPaginator<TKey, TValue>;
export type InvitationLinks = {
resend: string | null,
revoke: string | null,
};
export type InvitationRow = {
id: string,
email: string,
roles: RoleBadge[],
status: string,
expiresAt: string,
lastSentAt: string | null,
deliveryState: string,
invitedBy: string | null,
hasActions: boolean,
links: InvitationLinks,
actions: RowAction[],
message: string | null,
};
export type InviteMemberLinks = {
cancel: string,
};
export type InviteMemberMetadata = {
formUrl: string,
roleOptions: RoleOption[],
links: InviteMemberLinks,
};
export type InviteMemberPageProps = {
workspace: WorkspaceSummary,
payload: InviteMemberPayload,
metadata: InviteMemberMetadata,
};
export type InviteMemberPayload = {
email: string,
roles: string[],
};
export type InviteUserLinks = {
cancel: string,
};
export type InviteUserMetadata = {
formUrl: string,
roleOptions: RoleOption[],
links: InviteUserLinks,
};
export type InviteUserPageProps = {
payload: InviteUserPayload,
metadata: InviteUserMetadata,
};
export type InviteUserPayload = {
email: string,
roles: string[],
};
export type LengthAwarePaginator<TKey, TValue> = {
data: TKey extends string ? Record<TKey, TValue> : TValue[],
links: {
url: string | null,
label: string,
active: boolean,
}[],
meta: {
total: number,
current_page: number,
first_page_url: string,
from: number | null,
last_page: number,
last_page_url: string,
next_page_url: string | null,
path: string,
per_page: number,
prev_page_url: string | null,
to: number | null,
},
};
export type LengthAwarePaginatorInterface<TKey, TValue> = LengthAwarePaginator<TKey, TValue>;
export type LocalLoginOffer = {
url: string,
email: string,
};
export type MemberGrants = {
payload: MemberGrantsPayload,
metadata: MemberGrantsMetadata,
};
export type MemberGrantsMetadata = {
formUrl: string,
roleOptions: RoleOption[],
};
export type MemberGrantsPayload = {
roles: string[],
};
export type MemberLinks = {
show: string | null,
updateGrants: string | null,
suspend: string | null,
reinstate: string | null,
remove: string | null,
transferOwnership: string | null,
};
export type MemberPageLinks = {
back: string,
};
export type MemberPageMetadata = {
links: MemberPageLinks,
};
export type MemberPageProps = {
workspace: WorkspaceSummary,
member: MemberRow,
grants: MemberGrants | null,
metadata: MemberPageMetadata,
};
export type MemberRow = {
id: string,
user: UserSummary,
status: 'active' | 'suspended' | 'removed',
isOwner: boolean,
isSelf: boolean,
roles: RoleBadge[],
joinedAt: string | null,
hasActions: boolean,
links: MemberLinks,
actions: RowAction[],
acceptedWithOtherEmail: boolean,
invitedEmail: string | null,
};
export type MembersAbilities = {
invite: boolean,
manageMembers: boolean,
transferOwnership: boolean,
};
export type MembersLinks = {
invite: string | null,
};
export type MembersMetadata = {
refreshUrl: string,
search: string,
status: string | null,
links: MembersLinks,
abilities: MembersAbilities,
};
export type MembersPageProps = {
workspace: WorkspaceSummary,
members: MemberRow[],
pagination: Pagination,
invitations: InvitationRow[],
metadata: MembersMetadata,
tab: string,
tabs: MembersTab[],
table: MembersTable | null,
};
export type MembersTab = {
key: string,
label: string,
url: string,
count: number,
current: boolean,
};
export type MembersTable = {
rows: (MemberRow| InvitationRow)[],
columns: TableColumn[],
sort: TableSort | null,
search: string | null,
filters: Record<string, string>,
tabs: MembersTab[],
pagination: TablePagination,
emptyState: 'first-use' | 'no-results' | null,
};
export type PaginatedDataCollection<TKey, TValue> = LengthAwarePaginator<TKey, TValue>;
export type Pagination = {
currentPage: number,
lastPage: number,
perPage: number,
total: number,
previousUrl: string | null,
nextUrl: string | null,
};
export type RoleBadge = {
value: string,
label: string,
variant: string,
};
export type RoleOption = {
value: string,
label: string,
description: string | null,
};
export type RowAction = {
key: string,
label: string,
url: string,
method: string,
destructive: boolean,
confirm: RowActionConfirm | null,
};
export type RowActionConfirm = {
title: string,
body: string,
confirmLabel: string,
};
export type TableColumn = {
key: string,
label: string,
sortable: boolean,
hideable: boolean,
hiddenByDefault: boolean,
align: string | null,
srOnlyLabel: boolean,
};
export type TablePagination = {
page: number,
perPage: number,
total: number,
from: number | null,
to: number | null,
lastPage: number,
};
export type TableSort = {
column: string,
direction: 'asc' | 'desc',
};
export type UserAvatar = {
url: string | null,
initials: string,
colour: string,
};
export type UserColumn = {
key: string,
label: string,
};
export type UserGrants = {
payload: UserGrantsPayload,
metadata: UserGrantsMetadata,
};
export type UserGrantsMetadata = {
formUrl: string,
roleOptions: RoleOption[],
};
export type UserGrantsPayload = {
roles: string[],
};
export type UserLinks = {
show: string | null,
updateProfile: string | null,
updateGrants: string | null,
remove: string | null,
deactivate: string | null,
restore: string | null,
forcePasswordReset: string | null,
};
export type UserPageLinks = {
back: string,
};
export type UserPageMetadata = {
links: UserPageLinks,
};
export type UserPageProps = {
user: UserRow,
profile: UserProfile | null,
grants: UserGrants | null,
metadata: UserPageMetadata,
};
export type UserProfile = {
payload: UserProfilePayload,
metadata: UserProfileMetadata,
};
export type UserProfileMetadata = {
formUrl: string,
};
export type UserProfilePayload = {
name: string,
email: string,
};
export type UserRow = {
id: string,
user: UserSummary,
status: 'active' | 'deactivated',
isOwner: boolean,
isSelf: boolean,
isOperator: boolean,
roles: RoleBadge[],
joinedAt: string | null,
hasActions: boolean,
links: UserLinks,
twoFactorResettable: boolean,
columns: Record<string, string | number | boolean | null>,
};
export type UserSummary = {
id: string,
name: string,
email: string,
avatar: UserAvatar,
};
export type UsersAbilities = {
invite: boolean,
manageUsers: boolean,
};
export type UsersLinks = {
invite: string | null,
};
export type UsersMetadata = {
refreshUrl: string,
search: string,
role: string | null,
status: 'active' | 'deactivated' | 'all' | null,
roleOptions: RoleOption[],
columns: UserColumn[],
links: UsersLinks,
abilities: UsersAbilities,
};
export type UsersPageProps = {
users: UserRow[],
pagination: Pagination,
metadata: UsersMetadata,
};
export type WorkspaceSummary = {
id: string,
name: string,
};
