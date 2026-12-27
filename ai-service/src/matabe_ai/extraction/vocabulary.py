"""The words around the names of drugs and conditions that the rules understand. All in the form of "simplify": small
letters without accents. A word that is not here or in the knowledge base makes a text "unclear"."""

from matabe_ai.knowledge.words import simplify, tokens_of


def _words(text: str) -> frozenset[str]:
    return frozenset(tokens_of(text))


FILLERS = _words("""
    and or with for of on in to the a an is are has have had since patient known history hx evidence sign signs
    drug drugs medication medications tab tabs tablet tablets cap caps capsule capsules pill pills
    und oder mit bei von an am im der die das den dem ein eine ist hat hatte seit nach patientin bekannt bekannte
    bekannten bekannter anamnese zustand tablette tabletten kapsel kapseln medikament medikamente
    و یا با به از در سابقه مبتلا بیمار بیماری دارد دارای است قرص کپسول آمپول داروی دارو شناخته شده
""")

# The "no" stands in front of what is denied, or behind it
NO_BEFORE = _words("no not none nil denies without never kein keine keinen keiner keinem nicht ohne nie بدون عدم هیچ")
NO_AFTER = _words("denied negative excluded negativ verneint ausgeschlossen ندارد نداشته نداشت نیست منفی")
# In a prescription it means the opposite of a new drug
STOPPED = _words("stop stopped stopping discontinue discontinued pause paused abgesetzt absetzen pausiert قطع")

BUT = _words("but however aber jedoch sondern ولی اما")

OTHER_PERSON = _words("""
    mother father brother sister son daughter family familial parents uncle aunt
    mutter vater bruder schwester sohn tochter familie familiar eltern onkel tante
    مادر پدر برادر خواهر پسر دختر خانواده خانوادگی والدین
""")

ALLERGY = _words("""
    allergy allergies allergic hypersensitivity anaphylaxis anaphylactic intolerance
    allergie allergien allergisch uberempfindlichkeit unvertraglichkeit anaphylaxie
    آلرژی حساسیت
""")
NO_ALLERGY = _words("nkda nka")
TAKES = _words("takes taking treated nimmt behandelt مصرف میکند")

# German puts the two words together: Penicillinallergie
ALLERGY_ENDINGS = tuple(simplify(ending) for ending in ("allergie", "allergien", "unverträglichkeit"))
