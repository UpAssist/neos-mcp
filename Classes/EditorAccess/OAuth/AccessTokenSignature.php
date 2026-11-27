<?php

declare(strict_types=1);

namespace UpAssist\Neos\Mcp\EditorAccess\OAuth;

use Lcobucci\JWT\Encoding\JoseEncoder;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Lcobucci\JWT\Token\Parser;
use Lcobucci\JWT\UnencryptedToken;
use Lcobucci\JWT\Validation\Constraint\SignedWith;
use Lcobucci\JWT\Validation\Validator;
use Neos\Flow\Annotations as Flow;

/**
 * Recognises access tokens we issued: a JWT whose header says RS256 and whose signature verifies with our public key.
 * Anything else (alg "none", HS256 "signed" with the public key, another RSA algorithm, a foreign key, garbage) is
 * not ours. Claims are not looked at here.
 *
 * @Flow\Scope("singleton")
 */
class AccessTokenSignature
{
    /**
     * @Flow\Inject(lazy=false)
     * @var KeyProvider
     */
    protected $keyProvider;

    /**
     * @return UnencryptedToken|null the parsed token when it carries our signature, otherwise null
     * @throws \UpAssist\Neos\Mcp\EditorAccess\EditorAccessMisconfigured when the public key is missing or unusable
     */
    public function parse(string $token): ?UnencryptedToken
    {
        if (substr_count($token, '.') !== 2) {
            return null;
        }
        $publicKey = $this->keyProvider->publicKey();
        try {
            $jwt = (new Parser(new JoseEncoder()))->parse($token);
            $signedWith = new SignedWith(new Sha256(), InMemory::plainText($publicKey->getKeyContents(), $publicKey->getPassPhrase() ?? ''));
            if (!$jwt instanceof UnencryptedToken || !(new Validator())->validate($jwt, $signedWith)) {
                return null;
            }
        } catch (\Lcobucci\JWT\Exception | \InvalidArgumentException) {
            return null;
        }
        return $jwt;
    }
}
