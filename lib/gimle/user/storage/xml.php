<?php
declare(strict_types=1);
namespace gimle\user\storage;

use \gimle\xml\SimpleXmlElement;
use \gimle\User;
use \gimle\Exception;
use \gimle\MainConfig;

use function \gimle\sp;

use const \gimle\MAIN_STORAGE_DIR;

class Xml extends \gimle\user\UserBase
{
	private static $xmlFileLocation = null;

	public function save (): ?int
	{
		if (!$this->canSave()) {
			return null;
		}

		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');

		if ($this->id === null) {
			$this->id = max($this->getAi(), $sxml->getNextId('id', 'user'));
			$this->updateAi($this->id + 1);
			$user = $sxml->addChild('user');
			$user['id'] = $this->id;
			$user['created'] = $sxml->asDateTime();
		}
		else {
			$user = current($sxml->xpath('/users/user[@id=' . $this->id . ']'));
			$user[0] = null;
		}

		$name = $user->addChild('name');
		$sub = $name->addChild('first');
		$sub[0] = $this->firstName;
		if ($this->middleName !== null) {
			$sub = $name->addChild('middle');
			$sub[0] = $this->middleName;
		}
		$sub = $name->addChild('last');
		$sub[0] = $this->lastName;

		$email = $user->addChild('email');
		$email[0] = $this->email;

		$this->callUses('save');

		unset($user['groups']);
		if (!empty($this->groups)) {
			ksort($this->groups);
			$user['groups'] = implode(',', array_keys($this->groups));
		}

		$auth = $user->addChild('auth');
		foreach ($this->auth as $method => $params) {
			foreach ($params as $param) {
				$sub = $auth->addChild($method);
				foreach ($param as $key => $value) {
					if ($key === 'last_used') {
						$value = $sxml->asDateTime($value);
					}
					$sub[$key] = $value;
				}
			}
		}

		if (!empty($this->field)) {
			$fields = $user->addChild('fields');
			foreach ($this->field as $method => $values) {
				$group = $fields->addChild('group');
				$group['name'] = $method;
				foreach ($values as $index => $value) {
					if (is_array($value)) {
						$sub = $group->addChild('array');
						$sub['name'] = $index;
						foreach ($value as $subindex => $subvalue) {
							$subsub = $sub->addChild(self::getVarCType($subvalue));
							$subsub['name'] = $subindex;
							if ($subvalue === true) {
								$subsub[0] = 'true';
							}
							elseif ($subvalue === false) {
								$subsub[0] = 'false';
							}
							else {
								$subsub[0] = $subvalue;
							}
						}
					}
					else {
						$sub = $group->addChild(self::getVarCType($value));
						$sub['name'] = $index;
						if ($value === true) {
							$sub[0] = 'true';
						}
						elseif ($value === false) {
							$sub[0] = 'false';
						}
						else {
							$sub[0] = $value;
						}
					}
				}
			}
		}

		$uidsSxml = $user->addChild('uids');
		foreach ($this->uids as $uid => $uidData) {
			$uidSxml = $uidsSxml->addChild('uid');
			$uidSxml['id'] = $uid;
			$uidSxml['last_used'] = $this->asDateTime($uidData['last_used']);
			if (isset($uidData['asi'])) {
				$uidSxml['asi'] = $uidData['asi'];
			}
			foreach ($uidData['ips'] as $ip => $ipData) {
				$ipSxml = $uidSxml->addChild('ip');
				$ipSxml['last_used'] = $this->asDateTime($ipData['last_used']);
				$ipSxml[0] = $ip;
			}
		}

		$loginsSxml = $user->addChild('logins');

		foreach ($this->logins as $sid => $login) {
			$loginSxml = $loginsSxml->addChild('login');
			$loginSxml['dt'] = self::asDateTime($login['dt']);
			$loginSxml['ip'] = $login['ip'];
			$loginSxml['uid'] = $login['uid'];
			$loginSxml['auto'] = (((isset($login['auto'])) && ($login['auto'] === true)) ? 'true' : 'false');
			$loginSxml['lng'] = $login['lng'];
			$loginSxml['uagent'] = $login['uagent'];
		}

		if (method_exists($this, 'postSave')) {
			$this->postSave($user);
		}

		$sxml->save(self::getXmlLocation(), true);

		return $this->id;
	}

	public static function getGroupMembers ($group)
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$result = [];
		if (!is_int($group)) {
			$group = current($sxml->xpath('/users/group[@name=' . $sxml->real_escape_string($group) . ']'));
			if ($group === false) {
				return [];
			}
			$group = (int) $group['id'];
		}
		foreach ($sxml->xpath('/users/user') as $user) {
			$groups = (string) $user['groups'];
			if ($groups === '') {
				continue;
			}
			$groups = explode(',', $groups);
			$groups = array_map('trim', $groups);
			if (in_array($group, $groups)) {
				$result[] = self::xmlToUser($user);
			}
		}
		return $result;
	}

	public static function updateGroup (string $name, string $description, $edit, ?int $newid = null): bool
	{
		if (!is_int($edit)) {
			throw new \Exception('Not implemented.');
		}
		if ($newid !== null) {
			// Updating group id not implemented yet. Remember to update all user members of this group.
			return false;
		}
		if (!preg_match('/^[a-z\-]+$/', $name)) {
			return false;
		}
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$group = current($sxml->xpath('/users/group[@id=' . $sxml->real_escape_string((string) $edit) . ']'));
		if ($group === false) {
			return false;
		}
		$group['name'] = $name;
		$group[0] = $description;

		$sxml->save(self::getXmlLocation(), true);
		return true;
	}

	public static function addGroup (string $name, string $description, ?int $id = null): bool
	{
		if (($id !== null) && ($id < 3)) {
			return false;
		}
		if (!preg_match('/^[a-z\-]+$/', $name)) {
			return false;
		}
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$groups = $sxml->xpath('/users/group');

		foreach ($groups as $group) {
			if ((string) $group['name'] === $name) {
				return false;
			}
		}

		if ($id === null) {
			$id = 1001;
			foreach ($groups as $group) {
				if ((int) $group['id'] >= $id) {
					$id = ((int) $group['id']) + 1;
				}
			}
		}
		else {
			foreach ($groups as $group) {
				if ((int) $group['id'] === $id) {
					return false;
				}
			}
		}
		$new = new SimpleXmlElement('<group id=' . $sxml->real_escape_string((string) $id) . ' name=' . $sxml->real_escape_string($name) . '></group>');
		if (trim($description) !== '') {
			$new[0] = "\n\t\t" . trim($description) . "\n\t";
		}
		end($groups)->insertAfter($new);
		$groups = $sxml->xpath('/users/group');
		$arr = [];
		foreach ($groups as $group) {
			$arr[] = $group;
		}
		usort($arr, function ($a, $b) {
			return (int) $b['id'] <=> (int) $a['id'];
		});
		$sxml->remove('/users/group');
		foreach ($arr as $node) {
			current($sxml->xpath('/users'))->insertFirst($node);
		}

		$sxml->save(self::getXmlLocation(), true);

		return true;
	}

	public static function deleteGroup ($group): bool
	{
		if (!is_int($group)) {
			throw new \Exception('Not implemented.');
		}

		if ($group < 3) {
			throw new \Exception('Can not delete this group.');
		}

		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$found = current($sxml->xpath('/users/group[@id=' . $sxml->real_escape_string((string) $group) . ']'));
		if ($found === false) {
			return false;
		}
		$found->remove();

		$members = self::getGroupMembers($group);
		foreach ($members as $member) {
			$node = current($sxml->xpath('/users/user[@id="' . $member . '"]'));
			$nodeGroups = explode(',', (string) $node['groups']);
			$nodeGroups = array_map('trim', $nodeGroups);
			$key = array_search((string) $group, $nodeGroups);
			unset($nodeGroups[$key]);
			$node['groups'] = implode(',', $nodeGroups);
		}
		$sxml->save(self::getXmlLocation(), true);
		return true;
	}

	public function authLoad (string $type, array $params): bool
	{
		$user = $this->authGet($type, $params);
		if ($user !== null) {
			self::xmlToUser($user, $this);
			return true;
		}
		return false;
	}

	public function authUsed (string $type, array $params): bool
	{
		$user = $this->authGet($type, $params);
		if ($user !== null) {
			return true;
		}
		return false;
	}

	public static function asDateTime ($input = null): ?string
	{
		$sxml = new SimpleXmlElement('<dt/>');
		return $sxml->asDateTime($input);
	}

	public static function asUtime ($input = null): int
	{
		return strtotime($input);
	}

	public static function getGroups (): array
	{
		$return = [];
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$groups = $sxml->xpath('/users/group');
		if (empty($groups)) {
			$sxml->insertFirst('<group id="2" name="root">Server root.</group>');
			$sxml->save(self::getXmlLocation(), true);
			$groups = $sxml->xpath('/users/group');
		}
		foreach ($groups as $group) {
			$return[(int) $group['id']] = [
				'id' => (int) $group['id'],
				'name' => (string) $group['name'],
				'description' => trim((string) $group),
			];
		}
		return $return;
	}

	public static function getUser (int $id): User
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$user = current($sxml->xpath('/users/user[@id=' . $id . ']'));
		return self::xmlToUser($user, new User());
	}

	public function reload ()
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$user = current($sxml->xpath('/users/user[@id=' . $this->id . ']'));
		self::xmlToUser($user, $this);
	}

	public static function deleteUser (int $id): bool
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$user = current($sxml->remove('/users/user[@id=' . $id . ']'));
		if ((int) $user['id'] === $id) {
			$sxml->save(self::getXmlLocation(), true);
			return true;
		}
		return false;
	}

	public static function getUsers (): array
	{
		$return = [];
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		foreach ($sxml->xpath('/users/user') as $user) {
			$return[] = self::xmlToUser($user, new User());
		}
		return $return;
	}

	public static function getUserCount (): int
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$count = count($sxml->xpath('/users/user'));
		return $count;
	}

	public static function getByUid ($uid): ?User
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$xp = '/users/user/uids/uid[@id=' . $sxml->real_escape_string($uid) . ']/../..';
		$result = current($sxml->xpath($xp));
		if ($result !== false) {
			return self::xmlToUser($result);
		}

		return null;
	}

	public static function setXmlLocation (string $location): void
	{
		self::$xmlFileLocation = $location;
	}

	public static function verifyEmail (string $token): ?User
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$xp = '/users/user/auth/local[@verify=' . $sxml->real_escape_string($token) . ']/../..';
		$result = current($sxml->xpath($xp));
		if ($result === false) {
			return null;
		}
		$user = self::xmlToUser($result);
		if ($user !== false) {
			foreach ($user->auth['local'] as &$auth) {
				if ($auth['verify'] === $token) {
					unset($auth['verify']);
					$auth['verified'] = $user->asDateTime();
					$user->save();
					return $user;
				}
			}
		}

		return null;
	}

	public static function recover (string $email): ?User
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		$xp = '/users/user/auth/*[self::local or self::ldap][@email=' . $sxml->real_escape_string($email) . ']/../..';
		$result = current($sxml->xpath($xp));
		if ($result !== false) {
			return self::xmlToUser($result);
		}

		return null;
	}

	public static function checkRecovery (string $token, ?string $email = null, $validity = '-1 hour'): ?User
	{
		$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
		if ($email !== null) {
			$xp = '/users/user/auth/*[self::local or self::ldap][@email=' . $sxml->real_escape_string($email) . '][@recover=' . $sxml->real_escape_string($token) . ']/../..';
		}
		else {
			$xp = '/users/user/auth/*[self::local or self::ldap][@recover=' . $sxml->real_escape_string($token) . ']/../..';
		}
		$result = current($sxml->xpath($xp));
		if ($result === false) {
			return null;
		}

		if (is_string($validity)) {
			$validity = strtotime($validity);
		}

		$user = self::xmlToUser($result);
		foreach (['local', 'ldap'] as $provider) {
			if (isset($user->auth[$provider])) {
				foreach ($user->auth[$provider] as $auth) {
					if ($auth['recover'] === $token) {
						$dt = strtotime($auth['recover_dt']);
						if ($dt > $validity) {
							return $user;
						}
					}
				}
			}
		}

		return null;
	}

	public static function createInitial (array $data): User
	{
		$userxml = \gimle\xml\SimpleXmlElement::open(MAIN_STORAGE_DIR . 'users.xml');
		if (current($userxml->xpath('/users/user')) === false) {
			$user = new User();
			$user->email = $data['email'];
			$user->firstName = substr($data['email'], 0, strpos($data['email'], '@'));
			$user->lastName = substr($data['email'], strpos($data['email'], '@') + 1);
			$user->addLocalAuth($data['email'], $data['password']);
			$user->groups = [2 => 'root'];
			$res = $user->save();
			if ($res === null) {
				throw new Exception('Could not create user.', User::OTHER_ERROR);
			}
			return $user;
		}
	}

	protected static function getVarCType ($value): string
	{
		if (is_bool($value)) {
			return 'bool';
		}
		if (is_int($value)) {
			return 'int';
		}
		if (is_float($value)) {
			return 'float';
		}
		return 'string';
	}

	protected static function getXmlLocation (): string
	{
		if (self::$xmlFileLocation === null) {
			if (MainConfig::exists('user.location')) {
				self::$xmlFileLocation = MainConfig::get('user.location') . 'users.xml';
			}
			else {
				self::$xmlFileLocation = MAIN_STORAGE_DIR . 'users.xml';
			}
		}
		return self::$xmlFileLocation;
	}

	private function authGet (string $type, array $params): ?SimpleXmlElement
	{
		$type = strtolower($type);
		if (in_array($type, $this->authLoadTypes)) {
			$sxml = SimpleXmlElement::open(self::getXmlLocation(), '<users/>');
			$xp = '/users/user/auth/' . $type;
			foreach ($params as $name => $value) {
				$xp .= '[@' . $name . '=' . $sxml->real_escape_string($value) . ']';
			}
			$xp .= '/../..';
			$user = current($sxml->xpath($xp));

			if ($user !== false) {
				return $user;
			}
		}
		return null;
	}

	protected static function xmlToUser (SimpleXmlElement $sxml, ?User $user = null): User
	{
		if ($user ===  null) {
			$user = new User();
		}
		$user->id = (int) $sxml['id'];
		$user->firstName = (string) $sxml->name->first;
		if ((string) $sxml->name->middle !== '') {
			$user->middleName = (string) $sxml->name->middle;
		}
		$user->lastName = (string) $sxml->name->last;
		$user->email = (string) $sxml->email;

		$user->created = date('Y-m-d H:i:s', strtotime((string) $sxml['created']));

		$user->groups = [];
		$groups = explode(',', (string) $sxml['groups']);
		foreach ($groups as $group) {
			if (trim($group) !== '') {
				$user->groups[trim($group)] = '';
			}
		}

		$user->field = [];
		foreach ($sxml->xpath('./fields/group') as $group) {
			foreach ($group->xpath('./*') as $field) {
				$fieldName = $field->getName();
				if ($fieldName === 'array') {
					foreach ($field->xpath('./*') as $subfield) {
						$subfieldName = $subfield->getName();
						if ($subfieldName === 'int') {
							$user->field[(string) $group['name']][(string) $field['name']][(string) $subfield['name']] = (int) $subfield;
						}
						elseif ($subfieldName === 'bool') {
							if ((string) $subfield === 'true') {
								$user->field[(string) $group['name']][(string) $field['name']][(string) $subfield['name']] = true;
							}
							else {
								$user->field[(string) $group['name']][(string) $field['name']][(string) $subfield['name']] = false;
							}
						}
						elseif ($subfieldName === 'float') {
							$user->field[(string) $group['name']][(string) $field['name']][(string) $subfield['name']] = (float) $subfield;
						}
						else {
							$user->field[(string) $group['name']][(string) $field['name']][(string) $subfield['name']] = (string) $subfield;
						}
					}
				}
				else {
					if ($fieldName === 'int') {
						$user->field[(string) $group['name']][(string) $field['name']] = (int) $field;
					}
					elseif ($fieldName === 'bool') {
						if ((string) $subfield === 'true') {
							$user->field[(string) $group['name']][(string) $field['name']] = true;
						}
						else {
							$user->field[(string) $group['name']][(string) $field['name']] = false;
						}
					}
					elseif ($fieldName === 'float') {
						$user->field[(string) $group['name']][(string) $field['name']] = (float) $field;
					}
					else {
						$user->field[(string) $group['name']][(string) $field['name']] = (string) $field;
					}
				}
			}
		}

		$user->auth = [];
		foreach ($sxml->xpath('./auth/*') as $auth) {
			$sauth = [];
			foreach ($auth->attributes() as $name => $value) {
				if ($name === 'last_used') {
					$value = date('Y-m-d H:i:s', strtotime((string) $value));
				}
				$sauth[$name] = (string) $value;
			}
			$user->auth[$auth->getName()][] = $sauth;
		}

		$user->setNames();

		foreach ($sxml->xpath('./uids/uid') as $uid) {
			$ips = [];
			foreach ($uid->xpath('./ip') as $ip) {
				$ips[(string) $ip] = [
					'ip' => (string) $ip,
					'last_used' => date('Y-m-d H:i:s', strtotime((string) $ip['last_used'])),
				];
			}
			$user->uids[(string) $uid['id']] = [
				'uid' => (string) $uid['id'],
				'last_used' => date('Y-m-d H:i:s', strtotime((string) $uid['last_used'])),
				'ips' => $ips,
			];
			if ((isset($uid['asi'])) && ((string) $uid['asi'] !== '')) {
				$user->uids[(string) $uid['id']]['asi'] = (string) $uid['asi'];
			}
		}

		$user->logins = [];
		foreach ($sxml->xpath('./logins/login') as $login) {
			$user->logins[] = [
				'dt' => date('Y-m-d H:i:s', strtotime((string) $login['dt'])),
				'ip' => (string) $login['ip'],
				'uid' => (string) $login['uid'],
				'auto' => ((string) $login['auto'] === 'true' ? true : false),
				'lng' => (string) $login['lng'],
				'uagent' => (string) $login['uagent'],
			];
		}

		if (method_exists(static::class, 'postXmlToUser')) {
			static::postXmlToUser($sxml, $user);
		}

		return $user;
	}
}
